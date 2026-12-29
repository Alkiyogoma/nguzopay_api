<?php

return [

    /*
    | Where the Next.js portal lives. OAuth callbacks, email verification and
    | password-reset links send the browser back here.
    */
    'frontend_url' => rtrim(env('FRONTEND_URL', 'http://localhost:3000'), '/'),

    /*
    | Shared secret the portal sends with the browser's IP (X-NguzoPay-Client-IP) when it can't be
    | listed in TRUSTED_PROXIES, e.g. on Vercel (D-046). Empty = the header is ignored.
    | Must equal PORTAL_PROXY_SECRET in the portal and the value in Nginx's portal-secret snippet.
    */
    'portal' => [
        'proxy_secret' => (string) env('PORTAL_PROXY_SECRET', ''),
    ],

    'auth' => [
        // Lifetime of a portal API token, in minutes (Sanctum expiration).
        'token_ttl_minutes' => (int) env('AUTH_TOKEN_TTL_MINUTES', 60),
        'two_factor_challenge_ttl_minutes' => 10,
        'oauth_state_ttl_minutes' => 10,
        'oauth_exchange_ttl_seconds' => 120,
        // A portal session unused for this long is signed out (D-035). 0 turns it off.
        'idle_timeout_minutes' => (int) env('AUTH_IDLE_TIMEOUT_MINUTES', 120),
        // Wrong password/SMS confirmations before sensitive actions are paused (D-035).
        'step_up_max_attempts' => 5,
        'step_up_decay_minutes' => 15,
        // After a successful OTP we remember the device for this long; later logins
        // on the same device skip the OTP until it lapses. 0 turns the feature off.
        'trusted_device_ttl_hours' => (int) env('AUTH_TRUSTED_DEVICE_TTL_HOURS', 24),
    ],

    'otp' => [
        'length' => 6,
        'ttl_minutes' => (int) env('OTP_TTL_MINUTES', 5),
        'max_attempts' => 5,
    ],

    'sms' => [
        // "darsms" sends for real; "log" writes to the log (local, CI, tests).
        'driver' => env('SMS_DRIVER', 'log'),
        // Platform sender used for OTPs and until a business's own sender ID is approved.
        'default_sender_id' => env('SMS_DEFAULT_SENDER_ID', 'NGUZOPAY'),
        'darsms' => [
            'base_url' => env('DARSMS_BASE_URL', 'https://dev.darsms.co.tz/api/v1'),
            'api_key' => env('DARSMS_API_KEY'),
            // "api_key" sends X-API-Key: <key>; "bearer" sends Authorization: Bearer <key>.
            'auth' => env('DARSMS_AUTH', 'api_key'),
            'timeout' => (int) env('DARSMS_TIMEOUT', 10),
        ],
    ],

    /*
    | Outbound webhooks to merchants (D-038). Private/loopback targets are refused
    | unless this is on (local development and tests only; security-check fails it in production).
    */
    'webhooks' => [
        'timeout' => (int) env('WEBHOOKS_TIMEOUT', 10),
        'allow_private_targets' => (bool) env('WEBHOOKS_ALLOW_PRIVATE_TARGETS', false),
        'event_retention_days' => (int) env('WEBHOOKS_RETENTION_DAYS', 90),
    ],

    // Merchant API request logs shown in the developer portal (D-039).
    'api_logs' => [
        'retention_days' => (int) env('API_LOG_RETENTION_DAYS', 30),
    ],

    'invitations' => [
        'ttl_days' => 7,
    ],

    'kyc' => [
        'disk' => env('KYC_DISK', 'local'),
        'max_upload_kb' => 10 * 1024,
    ],

    /*
    | Collections (P1). NguzoPay holds one aggregator account per provider;
    | merchants are sub-accounts in our books, not at the provider.
    */
    'payments' => [
        // "mock" works everywhere except production; snippe and azampay need credentials below.
        'providers' => array_values(array_filter(explode(',', (string) env('PAYMENTS_PROVIDERS', 'mock')))),
        'default_provider' => env('PAYMENTS_DEFAULT_PROVIDER', 'mock'),
        // Sandbox environments let unverified businesses test collections.
        'require_active_business' => (bool) env('PAYMENTS_REQUIRE_ACTIVE_BUSINESS', true),
        'intent_ttl_minutes' => (int) env('PAYMENT_INTENT_TTL_MINUTES', 30),
        // Public HTTPS base that providers call back on: {base}/api/v1/webhooks/{provider}.
        'webhook_base_url' => rtrim((string) env('PAYMENTS_WEBHOOK_URL', env('APP_URL', 'http://localhost')), '/'),

        'mock' => [
            'secret' => env('MOCK_PROVIDER_SECRET', env('APP_KEY')),
        ],

        'snippe' => [
            'base_url' => env('SNIPPE_BASE_URL', 'https://api.snippe.sh'),
            'api_key' => env('SNIPPE_API_KEY'),
            'webhook_secret' => env('SNIPPE_WEBHOOK_SECRET'),
            'timeout' => (int) env('SNIPPE_TIMEOUT', 15),
            // Snippe wants a payer email; used when the customer has none and the business has none.
            'fallback_email' => env('SNIPPE_FALLBACK_EMAIL'),
            // Legacy (2026-01-01) callbacks have no X-Webhook-Timestamp and sign the body alone.
            // Snippe's current API signs "{timestamp}.{body}", so this is off unless a merchant account still needs it.
            'accept_legacy_signature' => (bool) env('SNIPPE_ACCEPT_LEGACY_SIGNATURE', false),
            // Payouts (D-042): sent by NGUZO finance from the admin payout drawer, paid from the Snippe balance.
            'payouts_enabled' => (bool) env('SNIPPE_PAYOUTS_ENABLED', false),
            'payout_min' => (int) env('SNIPPE_PAYOUT_MIN', 5000), // Snippe's minimum payout
        ],

        'azampay' => [
            'auth_url' => env('AZAMPAY_AUTH_URL', 'https://authenticator-sandbox.azampay.co.tz'),
            'base_url' => env('AZAMPAY_BASE_URL', 'https://sandbox.azampay.co.tz'),
            'app_name' => env('AZAMPAY_APP_NAME'),
            'client_id' => env('AZAMPAY_CLIENT_ID'),
            'client_secret' => env('AZAMPAY_CLIENT_SECRET'),
            'api_key' => env('AZAMPAY_API_KEY'),
            // Optional pinned callback public key (PEM). Otherwise fetched and cached for 24 h.
            'public_key' => env('AZAMPAY_PUBLIC_KEY'),
            // Azampay's docs disagree on what the callback signature covers; see DEVELOPMENT_PLAN §4.
            'signature_fields' => array_values(array_filter(explode(',', (string) env('AZAMPAY_SIGNATURE_FIELDS', 'utilityref,externalreference,transactionstatus,operator')))),
            // Signed callbacks are always verified. Unsigned ones (Azampay's sandbox sends no signature)
            // are accepted only from these addresses, for an open request and its exact amount.
            // The list is required in production. true = refuse unsigned callbacks altogether.
            'require_signature' => (bool) env('AZAMPAY_REQUIRE_SIGNATURE', false),
            'callback_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('AZAMPAY_CALLBACK_IPS', ''))))),
            'timeout' => (int) env('AZAMPAY_TIMEOUT', 15),
            // Azampay's callback does not report the fee: estimate it until statements arrive (P4).
            'fee_bps' => (int) env('AZAMPAY_FEE_BPS', 0),
            // Bank checkout (CRDB/NMB account debit with the payer's one-time code). Off until Azampay enables it.
            'bank_checkout' => (bool) env('AZAMPAY_BANK_CHECKOUT', false),

            /*
            | Disbursements (payouts to Airtel, Mixx/Tigo and AzamPesa wallets only, per the
            | schema's bankName enum). Every request carries checksum = Base64(RSA-PKCS#1 v1.5(
            | SHA-512(fields joined))) with Azampay's checksum key. Azampay supplies that key and
            | the fields, in order, at onboarding; until both are set, nothing is sent.
            | Field names are paths into the request body, e.g. destination.accountNumber.
            */
            'disbursement' => [
                'enabled' => (bool) env('AZAMPAY_DISBURSEMENT', false),
                'base_url' => env('AZAMPAY_DISBURSEMENT_URL', 'https://api-disbursement-sandbox.azampay.co.tz'),
                'checksum_public_key' => env('AZAMPAY_CHECKSUM_PUBLIC_KEY'),
                'checksum_fields' => array_values(array_filter(explode(',', (string) env('AZAMPAY_CHECKSUM_FIELDS', '')))),
                'lookup_checksum_fields' => array_values(array_filter(explode(',', (string) env('AZAMPAY_LOOKUP_CHECKSUM_FIELDS', '')))),
                // Name lookup also takes bank accounts ("bankName": "Azania Bank" in Azampay's schema). Off until tried in the sandbox (D-050).
                'lookup_banks' => (bool) env('AZAMPAY_LOOKUP_BANKS', false),
                // NguzoPay's payout float wallet at Azampay (the "source" of every transfer).
                'source_name' => env('AZAMPAY_SOURCE_NAME', 'NGUZO Innovations Limited'),
                'source_bank' => env('AZAMPAY_SOURCE_BANK', 'azampesa'),
                'source_account' => env('AZAMPAY_SOURCE_ACCOUNT'),
                'transfer_type' => env('AZAMPAY_TRANSFER_TYPE', 'MNO'),
                // The status endpoint path: the schema says /api/v1/azampay/transactionstatus, its samples /azampay/gettransactionstatus.
                'status_path' => env('AZAMPAY_DISBURSEMENT_STATUS_PATH', '/api/v1/azampay/transactionstatus'),
                // Restrict the (unsigned) disbursement callback to Azampay's addresses.
                'callback_ips' => array_values(array_filter(explode(',', (string) env('AZAMPAY_DISBURSEMENT_CALLBACK_IPS', '')))),
            ],
        ],

        /*
        | Azampay Bill Pay: Azampay calls NguzoPay (like a bank) so payers on Azampay
        | channels can pay NguzoPay control numbers. Every call carries an HS256 JWT
        | (claims userId, iat, exp; ≤120 s) and, with a body, Hash = hex(HMAC-SHA256(
        | secret, SHA-256(minified Data JSON))). The secret and userId come from Azampay.
        */
        'azampay_billpay' => [
            'secret' => env('AZAMPAY_BILLPAY_SECRET'),
            'user_id' => env('AZAMPAY_BILLPAY_USER_ID'),
            'allowed_ips' => array_values(array_filter(explode(',', (string) env('AZAMPAY_BILLPAY_ALLOWED_IPS', '')))),
            // Azampay's tokens live at most 120 s; allow this much clock drift on top.
            'leeway_seconds' => (int) env('AZAMPAY_BILLPAY_LEEWAY', 30),
            // Floor for partial payments on account numbers and partial invoices.
            'min_amount' => (int) env('AZAMPAY_BILLPAY_MIN_AMOUNT', 1000),
            // Azampay's Bill Pay fee is not reported per payment: estimate it until statements (P4).
            'fee_bps' => (int) env('AZAMPAY_BILLPAY_FEE_BPS', 0),
        ],

        /*
        | Selcom Checkout API: create order, then USSD wallet push. Requests are
        | HMAC-signed with the API secret. Selcom's webhook is confirmed through
        | order-status before anything is booked (its signature is undocumented).
        */
        'selcom' => [
            'base_url' => env('SELCOM_BASE_URL', 'https://apigw.selcommobile.com'),
            'vendor' => env('SELCOM_VENDOR'),         // till / vendor id, e.g. TILL6…
            'api_key' => env('SELCOM_API_KEY'),
            'api_secret' => env('SELCOM_API_SECRET'),
            // Signs the per-order webhook URL token; falls back to APP_KEY.
            'webhook_secret' => env('SELCOM_WEBHOOK_SECRET'),
            // Selcom requires a buyer email; used when neither the customer nor the business has one.
            'fallback_email' => env('SELCOM_FALLBACK_EMAIL'),
            'expiry_minutes' => (int) env('SELCOM_EXPIRY_MINUTES', 60),
            'timeout' => (int) env('SELCOM_TIMEOUT', 20),
            // Selcom's callback does not report the fee: estimate it until statements arrive (P4).
            'fee_bps' => (int) env('SELCOM_FEE_BPS', 0),
            // Payouts (P3): sent by NGUZO finance from the admin payout drawer, paid from
            // the Selcom float balance. Selcom documents several utility-payment paths
            // for cashin/transfer; the exact endpoint varies per merchant on-boarding,
            // so paths are config-driven and verified when real credentials arrive.
            'disbursement' => [
                'enabled' => (bool) env('SELCOM_PAYOUTS_ENABLED', false),
                'mobile_path' => env('SELCOM_PAYOUT_MOBILE_PATH', '/v1/utilitypayment/process'),
                'bank_path' => env('SELCOM_PAYOUT_BANK_PATH', '/v1/utilitypayment/process'),
                'status_path' => env('SELCOM_PAYOUT_STATUS_PATH', '/v1/utilitypayment/query'),
                'cancel_path' => env('SELCOM_PAYOUT_CANCEL_PATH', '/v1/utilitypayment/cancel'),
                // Selcom tags each wallet/bank with a "utilitycode" or "billerid" string. Keyed by our
                // mobile operator code / bank list code; defaults mirror Selcom's published utility codes.
                'wallet_codes' => [
                    'mpesa' => env('SELCOM_WALLET_MPESA', 'MPESA'),
                    'airtel' => env('SELCOM_WALLET_AIRTEL', 'AIRTEL'),
                    'tigo' => env('SELCOM_WALLET_TIGO', 'TIGO'),
                    'halopesa' => env('SELCOM_WALLET_HALOPESA', 'HALOTZ'),
                    'azampesa' => env('SELCOM_WALLET_AZAMPESA', 'AZAMPESA'),
                ],
                // Selcom only has a callback for some disbursement products; it is unsigned, so
                // the truth is read from the status endpoint (same rule as Azampay disbursements).
                'callback_ips' => array_values(array_filter(explode(',', (string) env('SELCOM_PAYOUT_CALLBACK_IPS')))),
                'payout_min' => (int) env('SELCOM_PAYOUT_MIN', 1000),
            ],
        ],

        /*
        | GoFreshPay / Moko Afrika — DRC (D-050). Two surfaces with different
        | auth and base URLs:
        |   MM:   POST https://api.gofreshpay.com/api/v1/gateway, body-based auth
        |         (merchant_id + merchant_secrete), action = debit/credit/verify,
        |         currency CDF or USD, phone format 243XXXXXXXXX.
        |   Card: POST https://uc.card.gofreshpay.com/api/v1/payment/orders,
        |         HMAC-SHA256 over "body + X-Timestamp" with api_secret, hosted
        |         checkout, redirect to data.links, 3DS at Cybersource, webhook
        |         signed X-FreshPay-Signature: t=UNIX,v1=HEX with callback_secret.
        | Webhook is centralised at /api/v1/webhooks/gofreshpay (MM, plain or
        | AES-128-CBC+HMAC-SHA256 when aes_key / hmac_key are set) and
        | /api/v1/webhooks/gofreshpay-card (card). Per-business accounts (D-043)
        | add /{token} suffixes and override the settings below.
        */
        'gofreshpay' => [
            'mm_base_url' => env('GOFRESHPAY_MM_BASE_URL', 'https://api.gofreshpay.com'),
            'card_base_url' => env('GOFRESHPAY_CARD_BASE_URL', 'https://uc-test.card.gofreshpay.com'),
            // MM body-auth credentials. Spelling "merchant_secrete" is intentional (the field name on their side).
            'mm_merchant_id' => env('GOFRESHPAY_MM_MERCHANT_ID'),
            'mm_merchant_secrete' => env('GOFRESHPAY_MM_MERCHANT_SECRETE'),
            // Card HMAC credentials.
            'card_api_key' => env('GOFRESHPAY_CARD_API_KEY'),
            'card_api_secret' => env('GOFRESHPAY_CARD_API_SECRET'),
            'card_callback_secret' => env('GOFRESHPAY_CARD_CALLBACK_SECRET'),
            // Opt-in encrypted MM callbacks (AES-128-CBC with IV == key, signed HMAC-SHA256 over the base64 body).
            // Both must be set for the webhook to be decrypted; otherwise plain JSON is accepted.
            'mm_aes_key' => env('GOFRESHPAY_MM_AES_KEY'),
            'mm_hmac_key' => env('GOFRESHPAY_MM_HMAC_KEY'),
            'timeout' => (int) env('GOFRESHPAY_TIMEOUT', 20),
            // Fallback for customers with no email (GoFreshPay requires email on every call).
            'fallback_email' => env('GOFRESHPAY_FALLBACK_EMAIL'),
            // Which currencies and MM operators this account supports (declared, not detected).
            'currencies' => array_values(array_filter(explode(',', (string) env('GOFRESHPAY_CURRENCIES', 'CDF,USD')))),
            'operators' => array_values(array_filter(explode(',', (string) env('GOFRESHPAY_OPERATORS', 'mpesa,orange,airtel,afrimoney')))),
            // Payouts (credit action). Off by default — merchants opt in.
            'payouts_enabled' => (bool) env('GOFRESHPAY_PAYOUTS_ENABLED', false),
            // The MM webhook signature window; Moko retries up to 5 times, so we hold a wide tolerance.
            'webhook_tolerance_seconds' => (int) env('GOFRESHPAY_WEBHOOK_TOLERANCE', 600),
            // Card webhook replay window (unix seconds, matches Moko's docs guidance).
            'card_webhook_tolerance_seconds' => (int) env('GOFRESHPAY_CARD_WEBHOOK_TOLERANCE', 300),
            // Minimum amounts set by Moko (card side): USD 1.00, CDF 500.00. Expressed in minor units (cents / centimes).
            'card_min_amount' => [
                'USD' => (int) env('GOFRESHPAY_CARD_MIN_USD_CENTS', 100),
                'CDF' => (int) env('GOFRESHPAY_CARD_MIN_CDF_CENTIMES', 50000),
            ],
            // MM has no documented floor; keep a conservative one per currency (minor units).
            'mm_min_amount' => [
                'CDF' => (int) env('GOFRESHPAY_MM_MIN_CDF', 100),
                'USD' => (int) env('GOFRESHPAY_MM_MIN_USD', 100),
            ],
        ],

        /*
        | CRDB "standard bills" biller: CRDB calls us over the VPN to verify a
        | control number and to post the payment. Requests are signed by CRDB
        | (SHA256withRSA); CRDB shares only its public key (.pem).
        */
        'crdb' => [
            'institution_id' => env('CRDB_INSTITUTION_ID'),
            // PEM text (\n for newlines) or a path to the .pem file CRDB sends.
            'public_key' => env('CRDB_PUBLIC_KEY'),
            'public_key_path' => env('CRDB_PUBLIC_KEY_PATH'),
            // CRDB's source addresses on the VPN; empty = no IP check (local only).
            'allowed_ips' => array_values(array_filter(explode(',', (string) env('CRDB_ALLOWED_IPS', '')))),
            // Tells CRDB which NguzoPay collection account to credit (agreed with CRDB).
            'payment_type' => env('CRDB_PAYMENT_TYPE', '1'),
            'fee_bps' => (int) env('CRDB_FEE_BPS', 0),
        ],

        /*
        | NMB "Biller Standard Integration API" (v1.4/1.5): NMB calls us for bill
        | inquiry and payment notification. A separate integration from CRDB:
        | own credentials, own collection account, own wire format (600/649).
        */
        'nmb' => [
            // Static Bearer token agreed with NMB (they derive it from our client id + shared secret).
            'bearer_token' => env('NMB_BEARER_TOKEN'),
            'client_id' => env('NMB_CLIENT_ID'),
            'allowed_ips' => array_values(array_filter(explode(',', (string) env('NMB_ALLOWED_IPS', '')))),
            'collection_account' => env('NMB_COLLECTION_ACCOUNT', ''),
            'product_code' => env('NMB_PRODUCT_CODE', ''),
            'bill_product_code' => env('NMB_BILL_PRODUCT_CODE', '001'),
            // 1 = NMB credits our account before notifying; 2 = after our 600 (649 then means no credit).
            'payment_plan' => (string) env('NMB_PAYMENT_PLAN', '2'),
            // Floor for minAmountToPay on partial bills.
            'min_amount' => (int) env('NMB_MIN_AMOUNT', 1000),
            'bill_expiry_days' => (int) env('NMB_BILL_EXPIRY_DAYS', 365),
            'fee_bps' => (int) env('NMB_FEE_BPS', 0),
        ],
    ],

    /*
    | NguzoPay's fee, absorbed by the merchant (D-015). Basis points of the
    | amount plus a fixed TZS amount; a business can override both.
    */
    'pricing' => [
        'fee_bps' => (int) env('NGUZOPAY_FEE_BPS', 0),
        'fee_fixed' => (int) env('NGUZOPAY_FEE_FIXED', 0),
        // Payments to a business's own provider account (D-043): fee billed monthly, unless a rate card says otherwise.
        'own_fee_bps' => (int) env('NGUZOPAY_OWN_FEE_BPS', 50), // 0.5%; the "own" rate card in Admin → Rate cards wins
        'own_fee_fixed' => (int) env('NGUZOPAY_OWN_FEE_FIXED', 0),
    ],

    // The monthly bill for own-account fees (D-045): issued on the 1st, due by the 3rd.
    'billing' => [
        'due_day' => (int) env('NGUZOPAY_BILL_DUE_DAY', 3),
        // How businesses pay NguzoPay, printed on every bill (e.g. "CRDB 015xxxxxxx, NGUZO Innovations Ltd").
        'pay_to' => env('NGUZOPAY_BILL_PAY_TO'),
        'email' => env('NGUZOPAY_BILLING_EMAIL', 'billing@nguzo.co.tz'),
        // NGUZO's own business on the platform (merchant code). Each bill becomes one of its invoices,
        // so businesses pay by mobile money (NguzoPay's Snippe/Azampay) or control number. Empty = manual only.
        'house_business' => env('NGUZOPAY_HOUSE_BUSINESS'),
    ],

    // Merchant support: email NGUZO staff get a ticket at, and the WhatsApp number the portal shows.
    'support' => [
        'email' => env('NGUZOPAY_SUPPORT_EMAIL', 'support@nguzo.co.tz'),
        'whatsapp' => env('NGUZOPAY_SUPPORT_WHATSAPP', '+255714000000'),
    ],

    // Withdrawals (D-027): paid by NGUZO finance until the payout rails (P3).
    'security' => [
        'burst' => max(2, (int) env('SECURITY_HOURLY_BURST', 5)),
        'alert_failures' => max(1, (int) env('SECURITY_ALERT_FAILURES', 5)),
        'failure_weight' => max(1, (int) env('SECURITY_FAILURE_WEIGHT', 10)),
    ],
    'payouts' => [
        'maximum' => (int) env('PAYOUT_MAX_TZS', 10000000000),
        'review_at' => (int) env('PAYOUT_REVIEW_TZS', 5000000),
        'cooldown' => (int) env('BENEFICIARY_COOLDOWN_MINUTES', 0),
        'min_amount' => (int) env('PAYOUT_MIN_AMOUNT', 1000),
        'fee_fixed' => (int) env('PAYOUT_FEE_FIXED', 0),
        // Withdrawal fee by the NguzoPay-account provider that pays it (D-044); the cheapest that can pay wins.
        'provider_fees' => [
            'snippe' => (int) env('PAYOUT_FEE_SNIPPE', 2000),
            'selcom' => (int) env('PAYOUT_FEE_SELCOM', 2000),
            'azampay' => (int) env('PAYOUT_FEE_AZAMPAY', 500),
        ],
        // NguzoPay's fee per payout a business sends from its own provider account (D-043), billed monthly.
        'own_fee_fixed' => (int) env('PAYOUT_OWN_FEE_FIXED', 500),
        // Beneficiary name checks (D-050). The stub answers locally and in tests; never in production.
        'name_lookup_stub' => (bool) env('PAYOUT_NAME_LOOKUP_STUB', in_array(env('APP_ENV'), ['local', 'testing'], true)),
    ],

    // T+0 sweep (D-016): payments up to the daily cut-off settle the same day.
    // Exception desk (P2-1, D-049): open suspense items older than this are emailed to NGUZO admins daily.
    'suspense' => [
        'alert_days' => (int) env('SUSPENSE_ALERT_DAYS', 2),
    ],

    'settlement' => [
        'cutoff' => env('SETTLEMENT_CUTOFF', '15:00'),
        'timezone' => env('SETTLEMENT_TIMEZONE', 'Africa/Dar_es_Salaam'),
    ],

    /*
    | Secrets vault (envelope encryption) for provider credentials and other
    | per-business secrets. Keys are base64 32-byte keys, keyed by version.
    | The active version encrypts; every listed version can decrypt, so keys
    | can be rotated without a data migration.
    */
    'vault' => [
        'active_key' => env('VAULT_ACTIVE_KEY', 'v1'),
        'keys' => array_filter([
            'v1' => env('VAULT_KEY_V1'),
            'v2' => env('VAULT_KEY_V2'),
        ]),
    ],
];
