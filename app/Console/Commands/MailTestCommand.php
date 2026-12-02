<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Sends one plain email through the configured mailer, to check the SMTP settings in .env. */
class MailTestCommand extends Command
{
    protected $signature = 'nguzopay:mail-test {email : Address to send the test email to}';

    protected $description = 'Send a test email through the configured mailer (MAIL_* settings)';

    public function handle(): int
    {
        $to = (string) $this->argument('email');
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->error('That is not a valid email address.');

            return self::FAILURE;
        }

        $mailer = config('mail.default');
        $this->line("Mailer: {$mailer} · host: ".(config("mail.mailers.{$mailer}.host") ?? '-').' · from: '.config('mail.from.address')." · to: {$to}");

        try {
            Mail::raw('NguzoPay test email. If you received this, email delivery works.', function ($message) use ($to) {
                $message->to($to)->subject('NguzoPay email test');
            });
        } catch (Throwable $e) {
            $this->error('Sending failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info($mailer === 'log'
            ? 'Written to storage/logs (MAIL_MAILER=log): nothing was sent.'
            : 'Accepted by the mail server. Check the inbox (and the spam folder).');

        return self::SUCCESS;
    }
}
