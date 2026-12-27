<?php

namespace App\Console\Commands;

use App\Domain\Identity\Models\User;
use App\Domain\Platform\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

class ProvisionStaffCommand extends Command
{
    protected $signature = 'nguzopay:provision-staff {email} {--ticket= : Approved provisioning reference}';

    protected $description = 'Invite a reserved-domain user without granting administrative privileges';

    public function handle(AuditLogger $audit): int
    {
        $email = strtolower(trim($this->argument('email')));
        $ticket = trim((string) $this->option('ticket'));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || ! User::reservedEmail($email) || ! preg_match('/^[a-zA-Z0-9_-]{3,64}$/D', $ticket)) {
            $this->error('Provide a staff mailbox and an approval ticket.');

            return self::FAILURE;
        }
        if (User::where('email', $email)->exists()) {
            $this->error('Existing account. Review identity and access before proceeding.');

            return self::FAILURE;
        }
        DB::transaction(function () use ($email, $audit, $ticket) {
            $user = User::create(['email' => $email]);
            $audit->record('security.staff_invited', $user, ['ticket' => $ticket, 'via' => 'console']);
        });
        if (Password::sendResetLink(['email' => $email]) !== Password::RESET_LINK_SENT) {
            $this->error('Account created. Request a password reset to retry delivery.');

            return self::FAILURE;
        }
        $this->info('Setup link queued. Require MFA before a separate administrator grant.');

        return self::SUCCESS;
    }
}
