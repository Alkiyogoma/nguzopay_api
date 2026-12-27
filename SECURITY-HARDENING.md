# NguzoPay security review • 27 December 2026

**Release status — local implementation only. Hold production rollout pending staging checks and incident review.** Findings describe code paths and potential consequences. No evidence of successful fraud or breach was available.

## Incident record • 23–24 December

The Users screen renders last_login_at. Names, sign-in methods and an Admin label in someone's name do not establish privileges, account creation time or authorization. The three local SQLite users did not match the reviewed aliases or staff addresses. Neither legal nor trading name matched CC Audit Payout. No NguzoPay project matched the connected Neon search. No production accounts, sessions, financial data or credentials changed.

Preserve and correlate the following using a restricted, read-only production snapshot and an approved incident ticket. Include 22–26 December EAT to capture surrounding activity. Record time zone and clock offset for every source. Restrict case exports to responders and retain hashes, source, custodian and collection times. Exclude passwords, raw bearer tokens, reset links and OTP contents.

1. Match CC Probe, CC Admin, Admin Test, Admin Probe, CC Audit, the pictured mailboxes and CC Audit Payout to stable user and business IDs. Check provisioning tickets, authorized QA windows, test owner and mailbox control independently.
2. Compare users.created_at, last login, verification timestamps, social accounts, MFA, current and historical platform grants, business_members, invitations, session creation and use, trusted devices and audit_logs. Correlate network and user-agent records with identity and proxy logs. Treat shared IPs as weak evidence.
3. Correlate admin routes, API key ownership, api_request_logs, role changes, access to other businesses, beneficiary changes, settlement destinations, payout approvals, payment attempts, inbound events, ledger entries and lines with bank and provider statements. Missing read logs leave access unknown. Separate provider-confirmed transfers from pending requests.
4. Preserve evidence before containment. After identity confirmation use a separate MFA administrator to revoke sessions, suspend a non-admin or remove admin access through Staff before suspension. Review and revoke affected API keys separately. If funds are at risk, pause new payouts, check provider-side pending transfers independently, preserve reconciliation and document each decision. No automatic quarantine by name.

## Findings and implementation

| Severity | Root cause and impact | Local change |
| --- | --- | --- |
| Critical | Amount mismatches were audited after recording payment. A missing amount inherited the intent amount. | Require a positive exact amount before credit. Route exceptions to suspense for review, check merchant connection ownership and preserve event deduplication. |
| High | Production could accept unsigned AzamPay collections based on source and matching transaction fields. | Production requires the existing signature verifier. Reject malformed body shapes and fractional TZS. Bound intake and event keys. Mock collections endpoint blocked in production. Unauthenticated payout notices still require provider status confirmation. |
| High | Admin reads relied on the role. Sensitive operations checked enrollment alone. | Require verified phone, enrollment and a completed challenge on the current token. Legacy wildcard and trusted-only tokens cannot pass. Keep existing per-operation confirmations. |
| High | Password registration issued a session before proof and accepted staff mailboxes. | Generic HTTP 202, no registration session, verification gate, reserved-domain checks on password, profile and OAuth paths, separate staff provisioning. New grants require verified email and MFA. |
| High | OTP checks and consumption were separate unguarded writes. Pending challenges could survive access changes. | Conditional attempt and consumption updates, OTP user checks for MFA, versioned challenges, locked reset and issuance, token and device revocation on role changes. |
| High | Direct disbursements lacked a consistent active-merchant gate. Repeated requests could race or reuse a key for different instructions. | Check active status, pause and amount limits. Recheck idempotency after locking, handle direct insert conflicts, reject changed actors, amounts or destinations. Production requests require an idempotency key. |
| High | High-value transfers did not consistently separate requester from approver. No global stop was available. | Require different admin for high-value approval. Block high-value direct sends. Pause requests, dispatch and manual completion while allowing provider reconciliation. Verified owners receive queued email for payout and beneficiary events. |
| High | Model-level history protections could be skipped by direct writes. | PostgreSQL and SQLite triggers reject updates and deletes on ledger_entries, ledger_lines and audit_logs. PostgreSQL also guards truncation. SQLite uses immediate write transactions and a busy timeout. |
| Medium | Long-lived credentials, limited account throttles and sensitive URL logs. | New portal tokens capped at an hour, new API keys default to 90 days, overlapping account, IP and IP plus user-agent limits, common password pattern rejection, nested audit redaction and minimal Nginx access logs. |

Existing safeguards retained include scoped merchant bindings, active membership policies, scoped merchant keys, separate admin routes, signed callbacks, step-up checks, balanced ledger postings, available-balance checks and row locks. Regression tests cover representative flows. No claim of exhaustive endpoint or external provider verification.

## Security Center

Use /admin/security after a full MFA login. The API uses GET and POST /api/v1/admin/security. Controls require confirmation and an incident reason. Changes and session metadata snapshots are audited. Self-targeting and direct suspension of admins are prohibited. Revocation removes portal tokens, trusted devices and active user-bound OTPs. Restoration creates no sessions.

The queue includes up to 100 matching accounts and recent callback, requested payout and admin records. Risk points are capped at 100. Defaults add 10 per failed login or confirmation over 24 hours, 20 for more than three unexpired tokens, 15 for shared registration networks and 30 for bursts of payout, beneficiary or grant activity. A match prompts review only. Session counts can include idle tokens. This is a limited review screen, not comprehensive fraud monitoring.

## Configuration and rollout

| Setting | Candidate value and effect |
| --- | --- |
| AUTH_TOKEN_TTL_MINUTES | 60. Require sign-in on expiry. Previously issued tokens retain their expiry. |
| BCRYPT_ROUNDS | 12 or higher. Keep the current bcrypt driver. |
| AZAMPAY_REQUIRE_SIGNATURE | true. Verify the key, provider field list and signed production delivery before enabling traffic. |
| PAYOUT_MAX_TZS | 10000000000, matching the previous API ceiling. Finance must select an appropriate lower limit where needed. |
| PAYOUT_REVIEW_TZS | 5000000. Direct transfers at or above this threshold are blocked. |
| BENEFICIARY_COOLDOWN_MINUTES | 60 in the example. Default 0 if absent. Applies to saved recipients after any update. Manually typed destinations are outside this control. |
| SECURITY_ALERT_FAILURES, SECURITY_FAILURE_WEIGHT, SECURITY_HOURLY_BURST | 5, 10, 5. Calibrate against legitimate merchant traffic. |

1. Review limits with finance. Inventory old tokens and nonexpiring keys. Confirm two independent verified admins can complete MFA. Provision a new mailbox with php artisan nguzopay:provision-staff EMAIL --ticket=APPROVED-ID under restricted console access. The recipient sets a password by email, verifies a phone and enables MFA. Grant access separately through Staff. The ticket is recorded, with authorization enforced by console access. Never promote a name match.
2. In isolated staging use synthetic data, isolated secrets, mail and SMS sinks and provider sandbox credentials. Exercise migration and rollback against a PostgreSQL clone, including triggers and concurrent payouts. Test signed AzamPay samples, missing fields, other providers, disputes, replay and reconciliation. Do not deploy if legitimate callbacks are unsigned or omit required amounts. Never downgrade validation to clear a backlog.
3. Confirm encrypted backups and restore a copy. Use a private database endpoint, TLS with certificate validation, separate migration and runtime roles, restricted egress, managed secrets and separate environments. Restrict runtime DDL and history mutation. Verify firewall and WAF rules, explicit proxy trust and HTTPS origins. Rotate confirmed exposed credentials with overlapping provider keys where supported. These infrastructure operations remain outstanding.
4. Run current Composer and npm production dependency audits in connected CI. Require passing tests, php artisan nguzopay:security-check with production-equivalent settings and nginx -t on the target. Check HTTP-only secure cookies, CSP and CSRF through the deployed proxy. The templates omit URLs from access logs. Review upstream and error logs separately.
5. After release authorization, drain workers and block financial writes at the edge. Apply php artisan migrate --force with the migration role. Deploy API, portal and workers together. Rebuild configuration and route caches, restart queue workers and reload validated Nginx configuration. Verify password registration, MFA login, admin denial, alerts, pause and resume in staging. Monitor rejection rates, queue lag, suspense and provider totals before releasing traffic.

## Rollback and recovery

- Keep financial writes blocked independently of the application during rollback. Restore the previous API, portal and workers as one release. Preserve additive columns and flags. Older code ignores pauses and suspensions, so enforce containment externally until protections are restored.
- For configuration or proxy regressions restore the prior settings or template, rebuild caches, validate Nginx and reload. Retain URL redaction. For callback failures isolate the affected rail and reconcile retained events against provider statements. Do not blindly resend payouts or credit rejected events.
- For schema rollback, export security state first. With explicit approval and only if these are the latest two migrations, php artisan migrate:rollback --step=2 removes triggers first and then control state and user columns. Prefer retaining the schema in production. Never restore stale balances over new postings. Use approved correcting entries.
- Revoked credentials stay revoked. Require fresh login and replacement keys. Restore a user or resume payouts only after independent review and record the reason.

## Verification and limitations

PHP 8.5.6, PHPUnit 11.5.58, 357 tests and 2,792 assertions passed on SQLite. The concurrency test starts two isolated processes against one temporary file and verifies only one reservation fits. Coverage includes MFA bypass denial, OTP replay, registration and mass assignment, staff privileges, tenant boundaries, forged and duplicate callbacks, mismatch handling, role restrictions, cooldown, payout pause, idempotency conflicts, notifications, audit deletion, suspension, rate limits and risk review. Both migrations applied, rolled back and reapplied on disposable SQLite. TypeScript and targeted ESLint passed. No browser or live provider test was run.

PostgreSQL startup was blocked by sandbox shared-memory permissions. Nginx was unavailable. Live Packagist and npm advisory checks failed DNS resolution. No clean dependency finding can be inferred. No production deployment, account containment, credential rotation, backup restore or network changes were performed.

Remaining work includes PostgreSQL tenant policies, exhaustive authorization coverage, full breached-password screening, phishing-resistant MFA, geographic and persistent-device signals, shared destination analysis, automated incident lifecycle and external alerting, per-merchant rolling limits, comprehensive reconciliation and independent provider integration validation. SMS-only owners without verified email receive no new mail notification. No refresh-token family exists. Expiry requires reauthentication. API keys remain separate from user sessions. Pausing cannot recall an already dispatched transfer.

## Modified files

Paths below are relative to the project root. This report is stored in backend/SECURITY-HARDENING.md.

### backend

- `backend/.env.example`
- `backend/SECURITY-HARDENING.md`
- `backend/app/Console/Commands/MakePlatformAdminCommand.php`
- `backend/app/Console/Commands/ProvisionStaffCommand.php`
- `backend/app/Domain/Business/Services/StaffService.php`
- `backend/app/Domain/Collections/Providers/AzampayProvider.php`
- `backend/app/Domain/Collections/Services/PaymentProcessor.php`
- `backend/app/Domain/Collections/Services/WebhookIngestor.php`
- `backend/app/Domain/Identity/Models/User.php`
- `backend/app/Domain/Identity/Notifications/MerchantSecurityNotice.php`
- `backend/app/Domain/Identity/Services/OtpService.php`
- `backend/app/Domain/Identity/Services/SessionIssuer.php`
- `backend/app/Domain/Identity/Services/SocialLoginService.php`
- `backend/app/Domain/Payouts/Services/PayoutService.php`
- `backend/app/Domain/Platform/Services/AuditLogger.php`
- `backend/app/Domain/Platform/Services/SecurityCheck.php`
- `backend/app/Http/Controllers/Api/V1/Admin/SecurityController.php`
- `backend/app/Http/Controllers/Api/V1/Admin/StaffController.php`
- `backend/app/Http/Controllers/Api/V1/ApiKeyController.php`
- `backend/app/Http/Controllers/Api/V1/Auth/OtpAuthController.php`
- `backend/app/Http/Controllers/Api/V1/Auth/PasswordAuthController.php`
- `backend/app/Http/Controllers/Api/V1/Auth/PasswordResetController.php`
- `backend/app/Http/Controllers/Api/V1/Collections/PayoutController.php`
- `backend/app/Http/Controllers/Api/V1/ProfileController.php`
- `backend/app/Http/Controllers/Api/V1/WebhookController.php`
- `backend/app/Http/Middleware/EnsureActiveAccount.php`
- `backend/app/Http/Middleware/EnsureTwoFactorEnabled.php`
- `backend/app/Providers/AppServiceProvider.php`
- `backend/config/database.php`
- `backend/config/nguzopay.php`
- `backend/database/migrations/2026_12_27_000001_security_controls.php`
- `backend/database/migrations/2026_12_27_000002_protect_financial_history.php`
- `backend/deploy/nginx/nguzopay-api.conf`
- `backend/deploy/nginx/nguzopay-portal.conf`
- `backend/routes/api.php`
- `backend/tests/Feature/Admin/AdminPanelTest.php`
- `backend/tests/Feature/Admin/BackOfficeTest.php`
- `backend/tests/Feature/Auth/OtpAuthTest.php`
- `backend/tests/Feature/Auth/PasswordAuthTest.php`
- `backend/tests/Feature/Business/KycReviewTest.php`
- `backend/tests/Feature/Business/MustFixTest.php`
- `backend/tests/Feature/Business/StaffTest.php`
- `backend/tests/Feature/Collections/AzampayDisbursementTest.php`
- `backend/tests/Feature/Collections/AzampayProviderTest.php`
- `backend/tests/Feature/Collections/BeneficiaryTest.php`
- `backend/tests/Feature/Collections/CollectionsFlowTest.php`
- `backend/tests/Feature/Collections/DefaultPricingTest.php`
- `backend/tests/Feature/Collections/DeveloperPlatformTest.php`
- `backend/tests/Feature/Collections/IntegrationStatusTest.php`
- `backend/tests/Feature/Collections/PayoutsAndApiKeysTest.php`
- `backend/tests/Feature/Collections/ProviderConnectionsTest.php`
- `backend/tests/Feature/Collections/SelcomDisbursementTest.php`
- `backend/tests/Feature/Collections/SettlementDetailTest.php`
- `backend/tests/Feature/Collections/SettlementSweepTest.php`
- `backend/tests/Feature/Collections/SnippeDisbursementTest.php`
- `backend/tests/Feature/Security/PortalSecurityTest.php`
- `backend/tests/Feature/Security/WithdrawalConcurrencyTest.php`
- `backend/tests/TestCase.php`

### frontend

- `frontend/src/app/(app)/admin/security/page.tsx`
- `frontend/src/app/(app)/b/[businessId]/developers/api-keys/page.tsx`
- `frontend/src/app/(auth)/register/register-form.tsx`
- `frontend/src/components/app/nav.ts`
- `frontend/src/lib/config.ts`
