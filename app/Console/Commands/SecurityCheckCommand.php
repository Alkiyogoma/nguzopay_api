<?php

namespace App\Console\Commands;

use App\Domain\Platform\Services\SecurityCheck;
use Illuminate\Console\Command;

/** Fails the deploy when a setting would leave money or accounts exposed (D-035). */
class SecurityCheckCommand extends Command
{
    protected $signature = 'nguzopay:security-check';

    protected $description = 'Check that security-critical settings are safe for production';

    public function handle(SecurityCheck $check): int
    {
        $results = $check->run();
        $failed = array_filter($results, fn ($r) => ! $r['ok']);

        $this->table(['', 'Check', 'Fix'], array_map(fn ($r) => [$r['ok'] ? 'OK' : 'FAIL', $r['check'], $r['detail']], $results));

        if ($failed) {
            $this->error(count($failed).' check(s) failed. Fix them before handling real money.');

            return self::FAILURE;
        }

        $this->info('All security checks passed.');

        return self::SUCCESS;
    }
}
