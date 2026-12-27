<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLES = ['ledger_entries', 'ledger_lines', 'audit_logs'];

    public function up(): void
    {
        $driver = DB::getDriverName();
        if ($driver === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE FUNCTION nguzopay_immutable_history() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    RAISE EXCEPTION 'NguzoPay financial history is append-only';
                END;
                $$
                SQL);
        }
        foreach (self::TABLES as $table) {
            if ($driver === 'pgsql') {
                DB::unprepared("CREATE TRIGGER guard_{$table} BEFORE UPDATE OR DELETE OR TRUNCATE ON {$table} FOR EACH STATEMENT EXECUTE FUNCTION nguzopay_immutable_history()");
            } elseif ($driver === 'sqlite') {
                foreach (['update', 'delete'] as $op) {
                    DB::unprepared("CREATE TRIGGER guard_{$table}_{$op} BEFORE {$op} ON {$table} BEGIN SELECT RAISE(ABORT, 'Append-only history'); END");
                }
            }
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();
        foreach (self::TABLES as $table) {
            if ($driver === 'pgsql') {
                DB::unprepared("DROP TRIGGER IF EXISTS guard_{$table} ON {$table}");
            } elseif ($driver === 'sqlite') {
                foreach (['update', 'delete'] as $op) {
                    DB::unprepared("DROP TRIGGER IF EXISTS guard_{$table}_{$op}");
                }
            }
        }
        if ($driver === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS nguzopay_immutable_history()');
        }
    }
};
