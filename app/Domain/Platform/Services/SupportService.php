<?php

namespace App\Domain\Platform\Services;

use App\Domain\Business\Models\Business;
use App\Domain\Identity\Models\User;
use App\Domain\Platform\Models\SupportTicket;
use App\Domain\Platform\Notifications\SupportTicketAnswered;
use App\Domain\Platform\Notifications\SupportTicketClosed;
use App\Domain\Platform\Notifications\SupportTicketOpened;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class SupportService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly InAppNotifier $bell,
    ) {}

    /** @param  array{category: string, subject: string, message: string, reply_email?: ?string, reply_phone?: ?string, priority?: ?string, business_id?: ?string}  $data */
    public function open(User $user, array $data): SupportTicket
    {
        if (! in_array($data['category'] ?? '', SupportTicket::CATEGORIES, true)) {
            throw ValidationException::withMessages(['category' => 'Choose what the message is about.']);
        }

        $key = 'support:open:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 10)) {
            throw ValidationException::withMessages(['message' => 'Too many messages from this account in the last hour. Try again later.']);
        }
        RateLimiter::hit($key, 3600);

        $business = null;
        if (! empty($data['business_id'])) {
            $business = Business::whereKey($data['business_id'])->first();
            if (! $business || ! $business->members()->where('user_id', $user->id)->exists()) {
                throw ValidationException::withMessages(['business_id' => 'You are not a member of this business.']);
            }
        }

        return DB::transaction(function () use ($user, $business, $data) {
            $ticket = SupportTicket::create([
                'number' => 'SUP-'.now()->format('ymd').'-'.strtoupper(bin2hex(random_bytes(2))),
                'business_id' => $business?->id,
                'user_id' => $user->id,
                'category' => $data['category'],
                'subject' => trim($data['subject']),
                'message' => trim($data['message']),
                'reply_email' => trim($data['reply_email'] ?? '') ?: $user->email,
                'reply_phone' => $data['reply_phone'] ?? $user->phone,
                'priority' => ($data['priority'] ?? null) === 'high' ? 'high' : 'normal',
            ]);

            $this->audit->record('support_ticket.opened', $ticket, ['number' => $ticket->number, 'category' => $ticket->category], actor: $user, business: $business);

            DB::afterCommit(function () use ($ticket) {
                $to = (string) config('nguzopay.support.email');
                if ($to) {
                    Notification::route('mail', $to)->notify(new SupportTicketOpened($ticket->id, 'support'));
                }
                Notification::route('mail', $ticket->reply_email)->notify(new SupportTicketOpened($ticket->id, 'sender'));

                $this->bell->toAdmins([
                    'type' => 'support.opened',
                    'title' => "New {$ticket->priority} ticket: {$ticket->subject}",
                    'body' => $ticket->number.' · '.$ticket->category,
                    'href' => "/admin/support/{$ticket->id}",
                ]);
            });

            return $ticket;
        });
    }

    public function reply(SupportTicket $ticket, User $admin, string $reply): SupportTicket
    {
        $reply = trim($reply);
        if ($reply === '') {
            throw ValidationException::withMessages(['reply' => 'Write a reply first.']);
        }
        if ($ticket->status === 'closed') {
            throw ValidationException::withMessages(['reply' => 'This ticket is closed. Open a new one.']);
        }

        return DB::transaction(function () use ($ticket, $admin, $reply) {
            $ticket->forceFill([
                'reply' => $reply,
                'status' => 'answered',
                'answered_at' => now(),
                'assigned_to' => $ticket->assigned_to ?: $admin->id,
            ])->save();

            $this->audit->record('support_ticket.answered', $ticket, ['number' => $ticket->number], actor: $admin, business: $ticket->business);

            DB::afterCommit(function () use ($ticket) {
                Notification::route('mail', $ticket->reply_email)->notify(new SupportTicketAnswered($ticket->id));
                $this->bell->toUser($ticket->user, [
                    'type' => 'support.answered',
                    'title' => 'Support replied to your message',
                    'body' => $ticket->number.' · '.$ticket->subject,
                    'href' => '/support',
                ]);
            });

            return $ticket->fresh();
        });
    }

    public function close(SupportTicket $ticket, User $admin): SupportTicket
    {
        if ($ticket->status === 'closed') {
            return $ticket;
        }

        return DB::transaction(function () use ($ticket, $admin) {
            $ticket->forceFill([
                'status' => 'closed',
                'closed_at' => now(),
                'assigned_to' => $ticket->assigned_to ?: $admin->id,
            ])->save();

            $this->audit->record('support_ticket.closed', $ticket, ['number' => $ticket->number], actor: $admin, business: $ticket->business);

            DB::afterCommit(function () use ($ticket) {
                Notification::route('mail', $ticket->reply_email)->notify(new SupportTicketClosed($ticket->id));
                $this->bell->toUser($ticket->user, [
                    'type' => 'support.closed',
                    'title' => 'Your support ticket was closed',
                    'body' => $ticket->number.' · '.$ticket->subject,
                    'href' => '/support',
                ]);
            });

            return $ticket->fresh();
        });
    }
}
