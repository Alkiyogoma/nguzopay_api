<?php

namespace Tests\Feature\Security;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Notifications\QueuedResetPassword;
use App\Domain\Platform\Models\AuditLog;
use App\Domain\Platform\Services\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PortalSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_is_generic_and_rejects_staff_domains_and_privileged_fields(): void
    {
        Notification::fake();
        $data = ['name' => 'Example', 'region' => 'Mwanza', 'password' => 'sample-123456',
            'password_confirmation' => 'sample-123456', 'is_platform_admin' => true, 'email_verified_at' => now()];
        $response = $this->postJson('/api/v1/auth/register', $data + ['email' => 'new@example.org'])->assertStatus(202)->json();
        foreach (['new@example.org', 'test@NGUZO.co.TZ', 'test@team.nguzo.co.tz'] as $email) {
            $this->postJson('/api/v1/auth/register', $data + ['email' => $email])->assertStatus(202)->assertExactJson($response);
        }
        $user = User::sole();
        $this->assertFalse($user->is_platform_admin);
        $this->assertNull($user->email_verified_at);
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => $data['password']])->assertUnprocessable();
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_staff_provisioning_does_not_grant_a_role_or_session(): void
    {
        Notification::fake();
        $this->artisan('nguzopay:provision-staff', ['email' => 'staff@nguzo.co.tz', '--ticket' => 'OPS-101'])->assertSuccessful();
        $user = User::sole();
        $this->assertFalse($user->is_platform_admin);
        $this->assertNull($user->password);
        $this->assertNull($user->email_verified_at);
        $this->assertSame(0, $user->tokens()->count());
        Notification::assertSentTo($user, QueuedResetPassword::class);
    }

    public function test_database_rejects_audit_tampering(): void
    {
        $event = app(AuditLogger::class)->record('testing', properties: ['nested' => ['confirm_password' => 'sensitive']]);
        $this->assertSame(['nested' => []], $event->properties);
        $this->expectException(QueryException::class);
        DB::table('audit_logs')->where('id', $event->id)->delete();
    }

    public function test_legacy_wildcard_is_not_mfa_proof(): void
    {
        $user = User::factory()->admin()->withTwoFactor()->create();
        $this->withToken($user->createToken('old')->plainTextToken)->getJson('/api/v1/admin/security')->assertForbidden();
    }

    public function test_only_a_completed_admin_challenge_grants_access(): void
    {
        $user = User::factory()->admin()->withTwoFactor()->create();
        $challenge = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password123'])->assertStatus(202)->json('challenge');
        $token = $this->postJson('/api/v1/auth/two-factor', ['challenge' => $challenge, 'code' => $this->lastOtp($user->phone)])->assertOk()->json('token');
        $this->withToken($token)->getJson('/api/v1/admin/security')->assertOk();
    }

    public function test_shared_network_triggers_review_without_suspending_users(): void
    {
        config(['nguzopay.security.burst' => 2]);
        $users = User::factory()->count(2)->create();
        foreach ($users as $user) {
            AuditLog::create(['user_id' => $user->id, 'action' => 'auth.registered', 'ip_address' => '192.0.2.10']);
        }
        $this->signIn(User::factory()->admin()->withTwoFactor()->create());
        $this->getJson('/api/v1/admin/security')->assertOk()->assertJsonCount(2, 'accounts')
            ->assertJsonPath('accounts.0.score', 15)->assertJsonPath('accounts.0.suspended_at', null);
    }

    public function test_review_controls_are_privileged_and_audited(): void
    {
        $target = $this->signIn(User::factory()->withTwoFactor()->create(['name' => 'CC Probe']));
        $target->createToken('portal');
        $url = '/api/v1/admin/security';
        $this->getJson($url)->assertForbidden();
        $admin = $this->signIn(User::factory()->admin()->withTwoFactor()->create());
        $this->getJson($url)->assertOk()->assertJsonPath('accounts.0.id', $target->id)->assertJsonPath('accounts.0.sessions', 1);
        $data = ['reason' => 'Review incident 123', 'user_id' => $target->id, 'action' => 'suspend'];
        $this->postJson($url, $data)->assertUnprocessable();
        $this->assertSame(1, $target->tokens()->count());
        $this->postJson($url, $data + ['confirm_password' => 'password123'])->assertOk();
        $this->assertNotNull($target->fresh()->suspended_at);
        $this->assertSame(0, $target->tokens()->count());
        $this->assertSame($admin->id, AuditLog::whereAction('security.suspend')->sole()->user_id);
        $this->signIn($target->fresh());
        $this->getJson('/api/v1/businesses')->assertForbidden();
    }
}
