-- /usr/local/share/nguzopay/manifest.sql
-- Fingerprint of the NguzoPay database: row counts, latest records and money totals.
-- Written next to every backup and re-run on the restored copy; the two must match
-- (rows written between the manifest and the dump can make the restored side slightly higher).
\pset footer off
SELECT 'rows.' || t AS item, n::text AS value FROM (
  SELECT 'users' t, count(*) n FROM users UNION ALL
  SELECT 'businesses', count(*) FROM businesses UNION ALL
  SELECT 'customers', count(*) FROM customers UNION ALL
  SELECT 'invoices', count(*) FROM invoices UNION ALL
  SELECT 'payment_intents', count(*) FROM payment_intents UNION ALL
  SELECT 'payments', count(*) FROM payments UNION ALL
  SELECT 'settlements', count(*) FROM settlements UNION ALL
  SELECT 'payouts', count(*) FROM payouts UNION ALL
  SELECT 'ledger_entries', count(*) FROM ledger_entries UNION ALL
  SELECT 'ledger_lines', count(*) FROM ledger_lines UNION ALL
  SELECT 'control_numbers', count(*) FROM control_numbers UNION ALL
  SELECT 'biller_calls', count(*) FROM biller_calls UNION ALL
  SELECT 'audit_logs', count(*) FROM audit_logs
) x
UNION ALL SELECT 'money.payments_amount_sum', coalesce(sum(amount),0)::text FROM payments
UNION ALL SELECT 'money.payouts_amount_sum', coalesce(sum(amount),0)::text FROM payouts
UNION ALL SELECT 'ledger.debits_minus_credits', (coalesce(sum(debit),0) - coalesce(sum(credit),0))::text FROM ledger_lines
UNION ALL SELECT 'last.payment', coalesce((SELECT provider || ':' || provider_reference || ' @ ' || created_at FROM payments ORDER BY created_at DESC, id DESC LIMIT 1), '-')
UNION ALL SELECT 'last.payout', coalesce((SELECT reference || ' @ ' || created_at FROM payouts ORDER BY created_at DESC, id DESC LIMIT 1), '-')
UNION ALL SELECT 'last.audit_log', coalesce((SELECT max(created_at)::text FROM audit_logs), '-');
