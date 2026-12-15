<?php

namespace Tests\Feature\Security;

use App\Domain\Business\Enums\StaffRole;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\PhoneNumber;
use App\Domain\Payouts\Models\Payout;
use App\Domain\Platform\Models\AuditLog;
use App\Domain\Platform\Services\SecurityCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** D-035: step-up confirmation, session hygiene, headers and production guards. */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): array
    {
        $user = User::factory()->withTwoFactor('255700000099')->create();
        $business = $this->businessWith($user, StaffRole::Owner, ['status' => 'active']);
        $this->signIn($user);

        return [$user, $business];
    }

    private function payout(string $businessId, array $extra = [])
    {
        return $this->postJson("/api/v1/businesses/{$businessId}/payouts", $extra + [
            'amount' => 1_000, 'channel' => 'mobile_money', 'recipient_name' => 'Asha', 'recipient_account' => '0689000809',
        ]);
    }

    public function test_withdrawals_need_the_password_and_lock_after_repeated_mistakes(): void
    {
        [$user, $business] = $this->owner();

        $this->payout($business->id)->assertUnprocessable()->assertJsonValidationErrors('confirm_password');
        $this->payout($business->id, ['confirm_password' => 'wrong-one'])->assertUnprocessable()
            ->assertJsonPath('errors.confirm_password.0', 'Your password is incorrect.');
        $this->assertSame(0, Payout::count());
        $this->assertSame(1, AuditLog::where('action', 'auth.step_up_failed')->count());

        // A correct password gets past step-up (the balance check then refuses: nothing collected yet).
        $this->payout($business->id, ['confirm_password' => 'password123'])->assertJsonValidationErrors('amount')
            ->assertJsonMissingValidationErrors('confirm_password');
        $this->assertSame(1, AuditLog::where('action', 'auth.step_up')->count());

        for ($i = 0; $i < 5; $i++) {
            $this->payout($business->id, ['confirm_password' => 'wrong-'.$i]);
        }
        // Locked, even with the right password, until the window passes.
        $this->payout($business->id, ['confirm_password' => 'password123'])->assertStatus(429)->assertJsonPath('code', 'step_up_locked');

        RateLimiter::clear('step-up:'.$user->id);
        $this->payout($business->id, ['confirm_password' => 'password123'])->assertJsonMissingValidationErrors('confirm_password');
    }

    public function test_settlement_account_and_api_keys_need_the_password(): void
    {
        [, $business] = $this->owner();
        $account = ['channel' => 'bank', 'bank_name' => 'CRDB', 'recipient_name' => 'Nguzo Ltd', 'recipient_account' => '0150123456789'];

        $this->putJson("/api/v1/businesses/{$business->id}/payouts/settlement-account", $account)->assertJsonValidationErrors('confirm_password');
        $this->putJson("/api/v1/businesses/{$business->id}/payouts/settlement-account", $account + ['confirm_password' => 'password123'])->assertOk();

        config(['nguzopay.webhooks.allow_private_targets' => true]);
        $key = ['name' => 'ERP', 'scopes' => ['balance:read'], 'callback_url' => 'https://erp.example/nguzopay', 'events' => ['*']];
        $this->postJson("/api/v1/businesses/{$business->id}/api-keys", $key)->assertJsonValidationErrors('confirm_password');
        $this->postJson("/api/v1/businesses/{$business->id}/api-keys", $key + ['confirm_password' => 'password123'])->assertCreated();
    }

    public function test_accounts_without_a_password_confirm_with_an_sms_code(): void
    {
        $user = User::factory()->withPhone('255711000222')->create(['password' => null]);
        $this->signIn($user);
        Notification::fake();

        $this->patchJson('/api/v1/me', ['email' => 'asha@example.com'])->assertJsonValidationErrors('confirm_code');

        $this->postJson('/api/v1/me/step-up/code')->assertOk()->assertJsonPath('phone_hint', PhoneNumber::mask('255711000222'));
        $code = $this->lastOtp('255711000222');
        $this->assertNotNull($code);

        $this->patchJson('/api/v1/me', ['email' => 'asha@example.com', 'confirm_code' => $code === '000000' ? '111111' : '000000'])
            ->assertJsonValidationErrors('confirm_code');
        $this->patchJson('/api/v1/me', ['email' => 'asha@example.com', 'confirm_code' => $code])->assertOk()->assertJsonPath('data.email', 'asha@example.com');
        // A code works once.
        $this->patchJson('/api/v1/me', ['email' => 'other@example.com', 'confirm_code' => $code])->assertJsonValidationErrors('confirm_code');
    }

    public function test_step_up_codes_are_limited_per_user(): void
    {
        $this->signIn(User::factory()->withPhone('255711000333')->create(['password' => null]));

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/me/step-up/code')->assertOk();
        }
        $this->postJson('/api/v1/me/step-up/code')->assertStatus(429);
    }

    public function test_changing_email_or_phone_needs_the_password(): void
    {
        Notification::fake();
        $user = User::factory()->withPhone('255765000111')->create();
        $other = $user->createToken('other-laptop');
        $this->signIn($user);

        $this->patchJson('/api/v1/me', ['email' => 'new@example.com'])->assertJsonValidationErrors('confirm_password');
        $this->patchJson('/api/v1/me', ['name' => 'Same email, no confirmation needed'])->assertOk();

        // Replacing a verified phone moves the second factor.
        $this->postJson('/api/v1/me/phone', ['phone' => '0765000999'])->assertOk();
        $code = $this->lastOtp('255765000999');
        $this->postJson('/api/v1/me/phone/verify', ['phone' => '0765000999', 'code' => $code])->assertJsonValidationErrors('confirm_password');
        $this->postJson('/api/v1/me/phone/verify', ['phone' => '0765000999', 'code' => $code, 'confirm_password' => 'password123'])
            ->assertOk()->assertJsonPath('data.phone', '255765000999');

        $this->assertNull($user->tokens()->find($other->accessToken->id), 'other sessions are signed out after a phone change');
    }

    public function test_turning_on_two_factor_signs_out_sessions_that_never_passed_it(): void
    {
        $user = User::factory()->withPhone('255765000444')->create();
        $user->createToken('old-session');
        $current = $user->createToken('current')->plainTextToken;

        $this->withToken($current)->putJson('/api/v1/me/two-factor', ['enabled' => true, 'password' => 'password123'])->assertOk();

        $this->assertSame(['current'], $user->tokens()->pluck('name')->all());
    }

    public function test_two_factor_without_a_verified_phone_fails_closed(): void
    {
        User::factory()->create(['email' => 'lost@example.com', 'two_factor_enabled' => true, 'phone' => null]);

        $this->postJson('/api/v1/auth/login', ['email' => 'lost@example.com', 'password' => 'password123'])
            ->assertUnprocessable()->assertJsonMissingPath('token');
        $this->assertSame(0, User::where('email', 'lost@example.com')->first()->tokens()->count());
    }

    public function test_unknown_and_wrong_password_logins_answer_the_same(): void
    {
        User::factory()->create(['email' => 'known@example.com']);

        $unknown = $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'whatever123'])->assertUnprocessable();
        $wrong = $this->postJson('/api/v1/auth/login', ['email' => 'known@example.com', 'password' => 'whatever123'])->assertUnprocessable();

        $this->assertSame($unknown->json('errors'), $wrong->json('errors'));
    }

    public function test_idle_sessions_are_signed_out(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('portal');

        $this->withToken($token->plainTextToken)->getJson('/api/v1/me')->assertOk();

        $token->accessToken->forceFill(['last_used_at' => now()->subMinutes(121)])->save();
        $this->app['auth']->forgetGuards();
        $this->withToken($token->plainTextToken)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_api_responses_carry_hardening_headers_and_are_not_cached(): void
    {
        $this->signIn();

        $this->getJson('/api/v1/me')->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/api/v1/meta')->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_only_web_urls_are_accepted_for_avatars_and_websites(): void
    {
        $user = $this->signIn();
        $business = $this->businessWith($user);

        $this->patchJson('/api/v1/me', ['avatar_url' => 'javascript:alert(1)'])->assertJsonValidationErrors('avatar_url');
        $this->patchJson('/api/v1/me', ['avatar_url' => 'http://tracker.example/pixel.png'])->assertJsonValidationErrors('avatar_url');
        $this->patchJson('/api/v1/me', ['avatar_url' => 'https://avatars.example/me.png'])->assertOk();
        $this->patchJson("/api/v1/businesses/{$business->id}", ['website' => 'javascript:alert(1)'])->assertJsonValidationErrors('website');
    }

    public function test_bank_callbacks_without_an_address_list_are_refused_in_production(): void
    {
        config(['nguzopay.payments.crdb.allowed_ips' => [], 'nguzopay.payments.nmb.allowed_ips' => [], 'nguzopay.payments.nmb.bearer_token' => 'tok']);
        $this->app->detectEnvironment(fn () => 'production');

        $this->postJson('/api/v1/billers/crdb', ['paymentReference' => '1'])->assertForbidden();
        $this->withToken('tok')->postJson('/api/v1/billers/nmb/inquiry', ['reference' => '1'])->assertForbidden()->assertJsonPath('statusCode', 649);
    }

    public function test_security_check_flags_unsafe_settings(): void
    {
        $failed = collect(app(SecurityCheck::class)->run())->where('ok', false)->pluck('check');

        // The test environment is deliberately unsafe: debug on, log SMS, mock provider.
        $this->assertTrue($failed->contains('APP_ENV is production'));
        $this->assertTrue($failed->contains('SMS is sent for real'));
        $this->artisan('nguzopay:security-check')->assertFailed();

        $json = json_encode(app(SecurityCheck::class)->run());
        $this->assertStringNotContainsString((string) config('app.key'), $json, 'never prints secret values');
    }

    public function test_admin_money_actions_need_the_password(): void
    {
        $admin = User::factory()->admin()->withTwoFactor('255700000777')->create();
        $this->signIn($admin);

        $this->postJson('/api/v1/admin/staff', ['email' => $admin->email, 'reason' => 'x'])->assertJsonValidationErrors('confirm_password');
    }
}
