<?php

namespace Tests\Feature\Auth;

use App\Domain\Identity\Models\TrustedDevice;
use App\Domain\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrustedDeviceTest extends TestCase
{
    use RefreshDatabase;

    public function test_sms_login_mints_trusted_device_token_and_later_logins_skip_otp(): void
    {
        User::factory()->withPhone('255712345678')->create();

        // First login — OTP required, trusted-device token returned.
        $this->postJson('/api/v1/auth/otp/request', ['phone' => '0712345678'])->assertOk();
        $code = $this->lastOtp('255712345678');

        $trusted = $this->postJson('/api/v1/auth/otp/verify', ['phone' => '0712345678', 'code' => $code])
            ->assertOk()
            ->assertJsonStructure(['token', 'trusted_device_token', 'trusted_device_expires_in'])
            ->json('trusted_device_token');

        $this->assertNotEmpty($trusted);
        $this->assertSame(1, TrustedDevice::count());

        app(\App\Domain\Notifications\Sms\SmsSender::class)->flush();

        // Second login same day — same token skips the OTP entirely.
        $this->postJson('/api/v1/auth/otp/request', [
            'phone' => '0712345678',
            'trusted_device_token' => $trusted,
        ])
            ->assertOk()
            ->assertJsonStructure(['token', 'user'])
            ->assertJsonMissing(['two_factor_required' => true]);

        // No new OTP was texted for the second login.
        $this->assertNull($this->lastOtp('255712345678'));
    }

    public function test_trusted_device_token_expires_and_new_otp_is_required(): void
    {
        User::factory()->withPhone('255712345678')->create();

        $this->postJson('/api/v1/auth/otp/request', ['phone' => '0712345678']);
        $trusted = $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => '0712345678',
            'code' => $this->lastOtp('255712345678'),
        ])->json('trusted_device_token');

        // After the TTL, the device is no longer trusted.
        $this->travel((int) config('nguzopay.auth.trusted_device_ttl_hours') + 1)->hours();

        app(\App\Domain\Notifications\Sms\SmsSender::class)->flush();

        $this->postJson('/api/v1/auth/otp/request', [
            'phone' => '0712345678',
            'trusted_device_token' => $trusted,
        ])->assertOk()->assertJsonMissing(['token' => null]);

        $this->assertNotNull($this->lastOtp('255712345678'), 'a fresh OTP was sent');
    }

    public function test_wrong_trusted_device_token_falls_back_to_otp(): void
    {
        User::factory()->withPhone('255712345678')->create();

        $this->postJson('/api/v1/auth/otp/request', [
            'phone' => '0712345678',
            'trusted_device_token' => 'this-token-does-not-exist',
        ])->assertOk();

        $this->assertNotNull($this->lastOtp('255712345678'));
    }

    public function test_two_factor_login_mints_trusted_device_token_and_skips_sms_next_time(): void
    {
        User::factory()->withPhone('255712000111')->create([
            'email' => 'fin@example.com',
            'two_factor_enabled' => true,
        ]);

        $challenge = $this->postJson('/api/v1/auth/login', ['email' => 'fin@example.com', 'password' => 'password123'])
            ->assertStatus(202)
            ->json('challenge');

        $trusted = $this->postJson('/api/v1/auth/two-factor', [
            'challenge' => $challenge,
            'code' => $this->lastOtp('255712000111'),
        ])
            ->assertOk()
            ->assertJsonStructure(['token', 'trusted_device_token'])
            ->json('trusted_device_token');

        $this->assertNotEmpty($trusted);

        app(\App\Domain\Notifications\Sms\SmsSender::class)->flush();

        // Next password sign-in with the trusted token skips the SMS second step.
        $this->postJson('/api/v1/auth/login', [
            'email' => 'fin@example.com',
            'password' => 'password123',
            'trusted_device_token' => $trusted,
        ])
            ->assertOk()
            ->assertJsonStructure(['token'])
            ->assertJsonMissing(['two_factor_required' => true]);

        $this->assertNull($this->lastOtp('255712000111'));
    }

    public function test_logout_everywhere_revokes_trusted_devices(): void
    {
        $user = User::factory()->withPhone('255712345678')->create();

        $this->postJson('/api/v1/auth/otp/request', ['phone' => '0712345678']);
        $trusted = $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => '0712345678',
            'code' => $this->lastOtp('255712345678'),
        ])->json('trusted_device_token');

        \Laravel\Sanctum\Sanctum::actingAs($user->fresh());
        $this->postJson('/api/v1/auth/logout-all')->assertOk();

        app(\App\Domain\Notifications\Sms\SmsSender::class)->flush();

        $this->postJson('/api/v1/auth/otp/request', [
            'phone' => '0712345678',
            'trusted_device_token' => $trusted,
        ])->assertOk();

        $this->assertNotNull($this->lastOtp('255712345678'), 'OTP is sent again after sign-out-everywhere');
    }
}
