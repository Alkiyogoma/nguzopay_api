<?php

namespace Tests\Feature\Admin;

use App\Domain\Business\Enums\BusinessStatus;
use App\Domain\Business\Enums\DocumentType;
use App\Domain\Business\Enums\StaffRole;
use App\Domain\Business\Models\Business;
use App\Domain\Business\Notifications\ChangesRequested;
use App\Domain\Identity\Models\User;
use App\Domain\Notifications\Jobs\SendSms;
use App\Domain\Platform\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BusinessDeleteAndMessageTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->admin()->withTwoFactor()->create(['password' => bcrypt('password123')]);
        $this->signIn($admin);

        return $admin;
    }

    public function test_admin_messages_a_business_requesting_changes(): void
    {
        Notification::fake();
        Queue::fake();

        $owner = User::factory()->create(['email' => 'owner@ex.test', 'phone' => '255712345678']);
        $business = $this->businessWith($owner, StaffRole::Owner, ['legal_name' => 'Hodari Ltd', 'status' => BusinessStatus::Submitted]);
        $this->admin();

        $this->postJson("/api/v1/admin/businesses/{$business->id}/request-changes", ['message' => 'short'])
            ->assertUnprocessable()->assertJsonValidationErrors('message');

        $this->postJson("/api/v1/admin/businesses/{$business->id}/request-changes", [
            'message' => 'The TIN certificate is out of date. Upload the most recent one and resubmit.',
        ])->assertOk()->assertJsonPath('delivered.email', true)->assertJsonPath('delivered.sms', true);

        Notification::assertSentTo([$owner], ChangesRequested::class, fn (ChangesRequested $n) => str_contains($n->message, 'TIN'));
        Queue::assertPushed(SendSms::class, fn (SendSms $job) => $job->purpose === 'business.changes_requested' && $job->to === ['255712345678']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'business.changes_requested', 'business_id' => $business->id]);

        // Status does not change — the business remains where it was.
        $this->assertSame(BusinessStatus::Submitted, $business->fresh()->status);
    }

    public function test_request_changes_needs_two_step(): void
    {
        $business = Business::factory()->create();
        $this->signIn(User::factory()->admin()->create()); // no 2FA

        $this->postJson("/api/v1/admin/businesses/{$business->id}/request-changes", ['message' => 'Please fix the registration document.'])
            ->assertForbidden()->assertJsonPath('code', 'two_factor_required');
    }

    public function test_admin_hard_deletes_a_business_and_every_dependent_row(): void
    {
        $owner = User::factory()->create();
        $business = $this->businessWith($owner, StaffRole::Owner, ['status' => BusinessStatus::Active]);
        $business->documents()->create([
            'type' => DocumentType::TinCertificate, 'disk' => 'local', 'path' => 'x.pdf',
            'original_name' => 'x.pdf', 'mime_type' => 'application/pdf', 'size' => 1,
        ]);
        $business->customers()->create(['name' => 'Juma', 'reference' => 'J-1', 'phone' => '255712000111']);

        $admin = $this->admin();

        // Wrong merchant code is refused.
        $this->deleteJson("/api/v1/admin/businesses/{$business->id}", ['merchant_code' => 'WRONG', 'reason' => 'Fraud confirmed with the owner.', 'confirm_password' => 'password123'])
            ->assertUnprocessable()->assertJsonValidationErrors('merchant_code');
        $this->assertDatabaseHas('businesses', ['id' => $business->id]);

        // Wrong password is refused.
        $this->deleteJson("/api/v1/admin/businesses/{$business->id}", ['merchant_code' => $business->code, 'reason' => 'Fraud confirmed with the owner.', 'confirm_password' => 'nope'])
            ->assertUnprocessable()->assertJsonValidationErrors('confirm_password');
        $this->assertDatabaseHas('businesses', ['id' => $business->id]);

        // Good: deletes the business and everything that depends on it.
        $this->deleteJson("/api/v1/admin/businesses/{$business->id}", [
            'merchant_code' => $business->code,
            'reason' => 'Fraud confirmed with the owner.',
            'confirm_password' => 'password123',
        ])->assertOk()->assertJsonPath('deleted', true);

        $this->assertDatabaseMissing('businesses', ['id' => $business->id]);
        $this->assertSame(0, DB::table('business_members')->where('business_id', $business->id)->count());
        $this->assertSame(0, DB::table('business_documents')->where('business_id', $business->id)->count());
        $this->assertSame(0, DB::table('customers')->where('business_id', $business->id)->count());

        $log = AuditLog::where('action', 'business.deleted')->sole();
        $this->assertSame($business->code, $log->properties['merchant_code']);
        $this->assertSame('Fraud confirmed with the owner.', $log->properties['reason']);
        $this->assertNull($log->business_id); // the row is gone, so nullOnDelete kicked in.
        $this->assertSame($admin->id, $log->user_id);
    }

    public function test_delete_needs_two_step(): void
    {
        $business = Business::factory()->create();
        $this->signIn(User::factory()->admin()->create()); // no 2FA

        $this->deleteJson("/api/v1/admin/businesses/{$business->id}", ['merchant_code' => $business->code, 'reason' => 'fraudulent application.'])
            ->assertForbidden()->assertJsonPath('code', 'two_factor_required');
    }
}
