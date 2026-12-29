<?php

namespace Tests\Feature;

use App\Domain\Platform\Models\InAppNotification;
use App\Domain\Platform\Models\SupportTicket;
use App\Domain\Platform\Notifications\SupportTicketAnswered;
use App\Domain\Platform\Notifications\SupportTicketClosed;
use App\Domain\Platform\Notifications\SupportTicketOpened;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SupportTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_merchant_opens_a_ticket_and_both_sides_get_an_email(): void
    {
        Notification::fake();
        config(['nguzopay.support.email' => 'support@nguzo.co.tz']);
        $user = $this->signIn();
        $business = $this->businessWith($user);

        $res = $this->postJson('/api/v1/support/tickets', [
            'business_id' => $business->id,
            'category' => 'payments',
            'subject' => 'A payment is stuck on processing',
            'message' => 'Intent 01ABC… has been processing for an hour. Nothing on the receipt.',
            'priority' => 'high',
        ])->assertCreated();

        $res->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.category', 'payments')
            ->assertJsonPath('data.priority', 'high');

        $ticket = SupportTicket::sole();
        $this->assertSame($user->id, $ticket->user_id);
        $this->assertSame($business->id, $ticket->business_id);
        $this->assertStringStartsWith('SUP-', $ticket->number);

        Notification::assertSentOnDemand(SupportTicketOpened::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'support@nguzo.co.tz' && $n->audience === 'support');
        Notification::assertSentOnDemand(SupportTicketOpened::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === $user->email && $n->audience === 'sender');
    }

    public function test_the_user_lists_their_own_tickets_with_the_support_contacts(): void
    {
        config(['nguzopay.support.email' => 'help@nguzo.co.tz', 'nguzopay.support.whatsapp' => '+255700000000']);
        $user = $this->signIn();
        SupportTicket::create(['number' => 'SUP-X', 'user_id' => $user->id, 'category' => 'account', 'subject' => 'hi', 'message' => 'hello world', 'reply_email' => $user->email]);

        $this->getJson('/api/v1/support/tickets')->assertOk()
            ->assertJsonPath('support_email', 'help@nguzo.co.tz')
            ->assertJsonPath('whatsapp', '+255700000000')
            ->assertJsonCount(1, 'data');
    }

    public function test_an_unknown_category_is_rejected(): void
    {
        $this->signIn();
        $this->postJson('/api/v1/support/tickets', ['category' => 'bogus', 'subject' => 's', 'message' => 'longer than ten.'])->assertStatus(422);
    }

    public function test_opening_a_ticket_also_fans_out_an_in_app_notification_to_every_platform_admin(): void
    {
        Notification::fake();
        \App\Domain\Identity\Models\User::factory()->create(['is_platform_admin' => true, 'email' => 'admin-a@nguzo.co.tz']);
        \App\Domain\Identity\Models\User::factory()->create(['is_platform_admin' => true, 'email' => 'admin-b@nguzo.co.tz']);
        $user = $this->signIn();

        $this->postJson('/api/v1/support/tickets', [
            'category' => 'payments', 'subject' => 'stuck', 'message' => 'A payment is stuck right now.',
        ])->assertCreated();

        $this->assertSame(2, InAppNotification::where('audience', 'admin')->where('type', 'support.opened')->count());
    }

    public function test_admin_replies_which_sends_mail_and_an_in_app_bell_to_the_sender(): void
    {
        Notification::fake();
        $sender = $this->signIn();
        $this->postJson('/api/v1/support/tickets', ['category' => 'account', 'subject' => 'locked out', 'message' => 'Cant sign in since Tuesday.'])->assertCreated();
        $ticket = SupportTicket::sole();

        $admin = \App\Domain\Identity\Models\User::factory()->admin()->withTwoFactor()->create();
        $this->signIn($admin);

        $this->postJson("/api/v1/admin/support/tickets/{$ticket->id}/reply", ['reply' => 'Try the forgot-password link and use your work email.'])
            ->assertOk()->assertJsonPath('data.status', 'answered');

        $fresh = $ticket->fresh();
        $this->assertSame('answered', $fresh->status);
        $this->assertSame($admin->id, $fresh->assigned_to);
        $this->assertNotNull($fresh->answered_at);

        Notification::assertSentOnDemand(SupportTicketAnswered::class, fn ($n, $c, $notifiable) => $notifiable->routes['mail'] === $sender->email);
        $this->assertSame(1, InAppNotification::where('audience', 'user')->where('user_id', $sender->id)->where('type', 'support.answered')->count());
    }

    public function test_admin_closes_a_ticket_and_the_sender_gets_a_close_notice(): void
    {
        Notification::fake();
        $sender = $this->signIn();
        $this->postJson('/api/v1/support/tickets', ['category' => 'other', 'subject' => 'thanks', 'message' => 'All resolved on my side now.'])->assertCreated();
        $ticket = SupportTicket::sole();

        $admin = \App\Domain\Identity\Models\User::factory()->admin()->withTwoFactor()->create();
        $this->signIn($admin);

        $this->postJson("/api/v1/admin/support/tickets/{$ticket->id}/close")->assertOk()->assertJsonPath('data.status', 'closed');
        $this->assertNotNull($ticket->fresh()->closed_at);
        Notification::assertSentOnDemand(SupportTicketClosed::class, fn ($n, $c, $notifiable) => $notifiable->routes['mail'] === $sender->email);
    }

    public function test_bell_inbox_lists_unread_and_mark_all_zeros_the_count(): void
    {
        $user = $this->signIn();
        InAppNotification::create(['user_id' => $user->id, 'audience' => 'user', 'type' => 'support.answered', 'title' => 'hi']);
        InAppNotification::create(['user_id' => $user->id, 'audience' => 'user', 'type' => 'support.closed', 'title' => 'closed']);

        $this->getJson('/api/v1/notifications/inbox')->assertOk()->assertJsonPath('unread', 2)->assertJsonCount(2, 'data');
        $this->postJson('/api/v1/notifications/inbox/read-all')->assertOk()->assertJsonPath('data.unread', 0);
        $this->assertSame(0, InAppNotification::whereNull('read_at')->count());
    }

    public function test_only_platform_admins_can_see_the_admin_inbox(): void
    {
        $this->signIn();
        $this->getJson('/api/v1/notifications/inbox?audience=admin')->assertForbidden();
    }
}
