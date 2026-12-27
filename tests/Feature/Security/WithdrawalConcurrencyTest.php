<?php

namespace Tests\Feature\Security;

use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Services\Ledger;
use App\Domain\Payouts\Models\Payout;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class WithdrawalConcurrencyTest extends TestCase
{
    public function test_parallel_requests_cannot_reserve_the_same_funds(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ngwithdraw');
        $workers = [];
        try {
            config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $path, 'database.connections.sqlite.url' => null]);
            DB::purge('sqlite');
            $this->assertSame($path, DB::connection()->getDatabaseName());
            $this->artisan('migrate', ['--force' => true])->assertSuccessful();
            $user = User::factory()->withTwoFactor()->create();
            $business = $this->businessWith($user, attributes: ['status' => 'active']);
            $ledger = app(Ledger::class);
            $ledger->post('test.credit', $business, [
                [$ledger->providerClearing('mock'), 100000, 0],
                [$ledger->merchantPayable($business), 0, 100000],
            ]);
            $code = <<<'CODE'
                require 'vendor/autoload.php';
                $app = require 'bootstrap/app.php';
                $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                if (!$app->environment('testing') || DB::connection()->getDatabaseName() !== $argv[1]) exit(2);
                $b = App\Domain\Business\Models\Business::findOrFail($argv[2]);
                $u = App\Domain\Identity\Models\User::findOrFail($argv[3]);
                echo "ready\n";
                while (!file_exists($argv[1].'.go')) usleep(1000);
                try {
                    app(App\Domain\Payouts\Services\PayoutService::class)->request($b, [
                        'amount' => 75000, 'channel' => 'mobile_money', 'recipient_name' => 'Test',
                        'recipient_account' => '0689000809', 'idempotency_key' => $argv[4],
                    ], $u);
                    echo 'reserved';
                } catch (Illuminate\Validation\ValidationException $e) {
                    if (!isset($e->errors()['amount'])) throw $e;
                    echo 'declined';
                }
                CODE;
            foreach (['first', 'second'] as $key) {
                $worker = new Process([PHP_BINARY, '-r', $code, $path, $business->id, $user->id, $key], base_path(), [
                    'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $path, 'DB_URL' => '',
                    'MAIL_MAILER' => 'array', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'PAYMENTS_PROVIDERS' => 'mock',
                ]);
                $workers[] = $worker;
                $worker->setTimeout(12)->start();
            }
            foreach ($workers as $worker) {
                $this->assertTrue($worker->waitUntil(fn ($type, $out) => str_contains($out, 'ready')), $worker->getErrorOutput());
            }
            touch($path.'.go');
            $results = [];
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
                $results[] = trim(str_replace('ready', '', $worker->getOutput()));
            }
            $this->assertEqualsCanonicalizing(['reserved', 'declined'], $results);
            $this->assertSame(1, Payout::count());
        } finally {
            foreach ($workers as $worker) {
                $worker->stop();
            }
            DB::purge('sqlite');
            if (file_exists($path.'.go')) {
                unlink($path.'.go');
            }
            unlink($path);
        }
    }
}
