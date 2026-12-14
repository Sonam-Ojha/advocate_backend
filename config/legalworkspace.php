<?php

/*
|--------------------------------------------------------------------------
| LegalWorkspace platform configuration
|--------------------------------------------------------------------------
|
| Single source of truth for product-level settings: branding, API
| versioning, localization, authentication options, feature flags, AI
| providers, notification channels and subscriptions.
|
| Every value is driven by environment variables so the platform can be
| re-branded or reconfigured per deployment without code changes. Never put
| credentials or secrets directly in this file.
|
| Values listed under "public" in App\Support\PlatformConfig are exposed to
| clients through GET /api/v1/config; everything else stays server-side.
|
*/

$csv = static fn (?string $value, array $default = []): array => $value === null || trim($value) === ''
    ? $default
    : array_values(array_filter(array_map('trim', explode(',', $value))));

return [

    'branding' => [
        'app_name' => env('BRAND_APP_NAME', env('APP_NAME', 'LegalWorkspace')),
        'company_name' => env('BRAND_COMPANY_NAME', 'RisoDev'),
        'support_email' => env('BRAND_SUPPORT_EMAIL') ?: null,
        'website_url' => env('BRAND_WEBSITE_URL') ?: null,
        'logo_url' => env('BRAND_LOGO_URL') ?: null,
    ],

    'api' => [
        // Version served by default and advertised to clients.
        'current_version' => env('API_CURRENT_VERSION', 'v1'),
        // Versions that are routed. Add "v2" here when routes/api/v2.php exists.
        'supported_versions' => ['v1'],
        // Requests per minute per user (or per IP for guests).
        'rate_limit_per_minute' => (int) env('API_RATE_LIMIT_PER_MINUTE', 120),
    ],

    'frontend' => [
        // Origins allowed by CORS and used to build links in emails.
        'urls' => $csv(env('FRONTEND_URLS'), ['http://localhost:5173']),
        // Web app base URL used in emails (password reset link).
        'app_url' => rtrim((string) (env('FRONTEND_APP_URL') ?: 'http://localhost:5173'), '/'),
    ],

    'localization' => [
        'default_locale' => env('APP_LOCALE', 'en'),
        'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),
        // Add a regional language by appending it here and adding lang/<code>.json.
        'supported_locales' => [
            'en' => ['native_name' => 'English', 'english_name' => 'English', 'dir' => 'ltr'],
            'hi' => ['native_name' => 'हिन्दी', 'english_name' => 'Hindi', 'dir' => 'ltr'],
        ],
    ],

    'auth' => [
        'email_password_enabled' => (bool) env('AUTH_EMAIL_PASSWORD_ENABLED', true),
        'mobile_otp_enabled' => (bool) env('AUTH_MOBILE_OTP_ENABLED', true),
        // Advocates register directly; professional verification is optional.
        'advocate_self_registration' => (bool) env('AUTH_ADVOCATE_SELF_REGISTRATION', true),
        // Phase 18 (D6): default for clients signing up by themselves; the console setting (app_settings) wins.
        'client_self_registration' => (bool) env('AUTH_CLIENT_SELF_REGISTRATION', true),
        'advocate_verification_required' => (bool) env('AUTH_ADVOCATE_VERIFICATION_REQUIRED', false),
        'otp' => [
            /*
            | Delivery driver. "log" is the development/test adapter: it writes
            | the code to the application log and is refused in production.
            | Real SMS/WhatsApp providers are added as drivers in
            | App\Services\Otp\OtpSenderFactory once credentials are approved;
            | their keys belong in .env only (AUTH_OTP_PROVIDER_*).
            */
            'driver' => env('AUTH_OTP_DRIVER', 'log'),
            // Development only: return the code in the API response so the
            // sign-in screens can show it. Ignored unless the driver is "log"
            // and APP_ENV is local or testing.
            'expose_test_code' => (bool) env('AUTH_OTP_EXPOSE_TEST_CODE', false),
            'length' => (int) env('AUTH_OTP_LENGTH', 6),
            'ttl_minutes' => (int) env('AUTH_OTP_TTL_MINUTES', 10),
            'max_attempts' => (int) env('AUTH_OTP_MAX_ATTEMPTS', 5),
            'resend_cooldown_seconds' => (int) env('AUTH_OTP_RESEND_COOLDOWN', 60),
            'max_per_hour' => (int) env('AUTH_OTP_MAX_PER_HOUR', 5),
            'default_country_code' => env('AUTH_DEFAULT_COUNTRY_CODE', '+91'),
        ],
        'mobile_token_name' => env('AUTH_MOBILE_TOKEN_NAME', 'mobile'),
        // Lifetime of mobile app tokens (minutes). Web uses the session lifetime.
        'token_ttl_minutes' => (int) env('AUTH_TOKEN_TTL_MINUTES', 60 * 24 * 30),
        // Sign-in attempts per minute (per account + IP); Super Admin is stricter.
        'login_attempts_per_minute' => (int) env('AUTH_LOGIN_ATTEMPTS_PER_MINUTE', 5),
        'admin_login_attempts_per_minute' => (int) env('AUTH_ADMIN_LOGIN_ATTEMPTS_PER_MINUTE', 3),
        // Sign-in, OTP and SMS tracking for Super Admin analytics (never codes,
        // passwords, tokens, phone numbers or emails; see docs/SUPER_ADMIN_REQUIREMENTS.md).
        'tracking' => [
            'event_retention_days' => (int) env('AUTH_EVENT_RETENTION_DAYS', 365),
            'sms_retention_days' => (int) env('SMS_DELIVERY_RETENTION_DAYS', 730),
        ],
    ],

    /*
    | Client and case management (Phase 05).
    */
    'practice' => [
        // Days a client portal invitation link stays valid.
        'invitation_ttl_days' => (int) env('PRACTICE_INVITATION_TTL_DAYS', 7),
        // List pagination.
        'per_page' => (int) env('PRACTICE_PER_PAGE', 15),
        'max_per_page' => 50,
        // Used for "today" (hearing dates) when an organization has no timezone.
        'default_timezone' => env('PRACTICE_DEFAULT_TIMEZONE', 'Asia/Kolkata'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Chambers (Phase 08)
    |--------------------------------------------------------------------------
    | Default permissions per membership role (owner and admin always have
    | every permission). A chamber's owner can change them per role and per
    | member; see docs/CHAMBERS.md. Keys: App\Enums\ChamberPermission.
    */
    'chambers' => [
        'invitation_ttl_days' => (int) env('CHAMBER_INVITATION_TTL_DAYS', 7),
        'max_team_size' => 20,
        'audit_per_page' => 25,
        'activity_per_page' => 30,
        'role_permissions' => [
            // finances.view / finances.manage (Phase 13) are given to no role by default: owners and admins only.
            'senior_advocate' => [
                'practice.view_all', 'cases.manage', 'work.assign', 'hearings.manage', 'documents.upload',
                'documents.share', 'documents.restricted', 'members.invite', 'chamber.statistics', 'audit.view',
            ],
            'advocate' => ['cases.manage', 'hearings.manage', 'documents.upload', 'documents.share'],
            'junior_advocate' => ['hearings.manage', 'documents.upload'],
            'staff' => ['documents.upload'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Documents (Phase 06)
    |--------------------------------------------------------------------------
    | Files are stored on a private disk: "documents" (local,
    | storage/app/private/documents) or "s3" (AWS S3, credentials in .env;
    | not set up yet). Each version remembers its disk, so changing the disk
    | later keeps older files readable.
    */
    'documents' => [
        'disk' => env('DOCUMENTS_DISK', 'documents'),
        'max_upload_mb' => (int) env('DOCUMENTS_MAX_UPLOAD_MB', 25),
        'max_files_per_upload' => (int) env('DOCUMENTS_MAX_FILES', 10),
        'scan_max_pages' => (int) env('DOCUMENTS_SCAN_MAX_PAGES', 30),
        'scan_max_page_mb' => (int) env('DOCUMENTS_SCAN_MAX_PAGE_MB', 15),
        // Extension => MIME types accepted for it (checked against the file's content).
        'types' => [
            'pdf' => ['application/pdf'],
            'jpg' => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png' => ['image/png'],
            'webp' => ['image/webp'],
            'doc' => ['application/msword', 'application/vnd.ms-office', 'application/octet-stream'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
            'xls' => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/octet-stream'],
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
            'txt' => ['text/plain'],
        ],
        'ocr' => [
            // tesseract-js: local Node helper in backend/ocr (npm install there) — default.
            // tesseract:    the Tesseract program (DOCUMENTS_OCR_TESSERACT_BINARY), with eng + hin data.
            // none:         no OCR; text layers of PDFs and Word files are still read.
            'engine' => env('DOCUMENTS_OCR_ENGINE', 'tesseract-js'),
            'languages' => env('DOCUMENTS_OCR_LANGUAGES', 'eng+hin'),
            'node_binary' => env('DOCUMENTS_OCR_NODE_BINARY', 'node'),
            'tesseract_binary' => env('DOCUMENTS_OCR_TESSERACT_BINARY', 'tesseract'),
            'timeout_seconds' => (int) env('DOCUMENTS_OCR_TIMEOUT', 180),
        ],
        // A preview is logged at most once per person and document in this window.
        'view_log_minutes' => 10,
    ],

    /*
    | Feature flags. A module is only enabled once it is actually implemented
    | and tested; flags default to false until then.
    */
    'features' => [
        'case_management' => (bool) env('FEATURE_CASE_MANAGEMENT', true),
        'hearings_calendar' => (bool) env('FEATURE_HEARINGS_CALENDAR', true),
        'tasks' => (bool) env('FEATURE_TASKS', true),
        'chambers' => (bool) env('FEATURE_CHAMBERS', true),
        'client_portal' => (bool) env('FEATURE_CLIENT_PORTAL', true),
        'documents' => (bool) env('FEATURE_DOCUMENTS', true),
        // Client fees, payments, income and expenses (Phase 13).
        'billing' => (bool) env('FEATURE_BILLING', true),
        // Advocate network and case referrals (Phase 13).
        'network' => (bool) env('FEATURE_NETWORK', true),
        'ai_assistant' => (bool) env('FEATURE_AI_ASSISTANT', true),
        'subscriptions' => (bool) env('FEATURE_SUBSCRIPTIONS', true),
        'court_tracker' => (bool) env('FEATURE_COURT_TRACKER', true),
        // Chat: direct, case and group conversations (Phase 14).
        'messaging' => (bool) env('FEATURE_MESSAGING', true),
        // Advocate community: posts, questions, comments (Phase 14).
        'community' => (bool) env('FEATURE_COMMUNITY', true),
    ],

    /*
    | AI providers (future phase). Keys are read from the environment only.
    | "driver" selects the default provider: claude | openai | ollama | null.
    */
    'ai' => [
        // Phase 09 (contract: docs/AI_INTEGRATION.md). These values seed the
        // settings a Super Admin manages in the admin portal (stored in the
        // database, API keys encrypted); .env keys stay the fallback.
        // Provider used before a Super Admin saves settings: claude|openai|ollama|mock.
        'driver' => env('AI_DRIVER') ?: null,
        'fallback_providers' => array_values(array_filter(array_map('trim', explode(',', (string) env('AI_FALLBACK_PROVIDERS', ''))))),
        'timeout_seconds' => (int) env('AI_TIMEOUT_SECONDS', 60),
        'connect_timeout_seconds' => (int) env('AI_CONNECT_TIMEOUT_SECONDS', 10),
        'max_output_tokens' => (int) env('AI_MAX_OUTPUT_TOKENS', 2048),
        // Messages of the conversation sent back to the provider as context.
        'history_messages' => (int) env('AI_HISTORY_MESSAGES', 20),
        'max_message_length' => 8000,
        // Default per-user limits; empty = no limit, 0 = no requests.
        'limits' => [
            'daily_requests' => env('AI_DAILY_REQUEST_LIMIT', 50),
            'monthly_requests' => env('AI_MONTHLY_REQUEST_LIMIT', 1000),
            'daily_tokens' => env('AI_DAILY_TOKEN_LIMIT', 200000),
            'monthly_tokens' => env('AI_MONTHLY_TOKEN_LIMIT', 3000000),
        ],
        // Usage days and months are counted in this timezone.
        'timezone' => env('AI_USAGE_TIMEZONE', 'Asia/Kolkata'),
        // Deterministic offline provider for automated tests and local demos.
        // Refused outside the local and testing environments.
        'mock_enabled' => (bool) env('AI_MOCK_PROVIDER', false),
        // Case and document data are never sent to an external provider
        // (owner decision for Phase 10: local providers only; docs/LEGAL_AI.md).
        'allow_case_data_external' => false,
        // Phase 10: document passages and semantic search. Embeddings come from
        // the Ollama server (local, free); without it, keyword search is used.
        'embeddings' => [
            'model' => env('AI_EMBEDDING_MODEL') ?: 'nomic-embed-text',
            'chunk_characters' => 1200,
            'chunk_overlap' => 200,
            'max_chunks_per_document' => 400,
            'batch_size' => 32,
        ],
        // Legal knowledge base (docs/LEGAL_KNOWLEDGE_BASE.md): retrieval from the reference library and
        // judgment imports from the free, openly licensed AWS Open Data datasets (no account, no key).
        'library' => [
            'passages' => 4,
            'min_similarity' => (float) env('AI_LIBRARY_MIN_SIMILARITY', 0.7),
            'max_chunks_per_source' => 600,
            'translate_queries' => (bool) env('AI_LIBRARY_TRANSLATE_QUERIES', true),
            // What a provision says comes only from text held in the library: a question that only asks
            // for a provision the library has no text of is answered by the server, not by a model.
            'strict_statutes' => (bool) env('AI_LIBRARY_STRICT_STATUTES', true),
            // No reference from a model's memory (ReferenceGuard): a line of an answer that cites a section or a
            // judgment which is neither verified, nor in the material given, nor in the question is removed.
            // `all` (sections and judgments), `judgments` (sections stay, marked "not verified") or `off`.
            'strict_references' => env('AI_LIBRARY_STRICT_REFERENCES', 'all'),
            'open_data' => [
                'endpoint' => env('LEGAL_OPEN_DATA_ENDPOINT') ?: 'https://{bucket}.s3.ap-south-1.amazonaws.com',
                'supreme_court_bucket' => 'indian-supreme-court-judgments',
                'high_court_bucket' => 'indian-high-court-judgments',
                'timeout_seconds' => 60,
                'max_pdf_kb' => 8192,
                'min_text_characters' => 500,
                'max_per_run' => 100,
            ],
        ],
        // Context budget (characters) of what the case / document assistant reads.
        'context_characters' => (int) env('AI_CONTEXT_CHARACTERS', 12000),
        'case_passages' => 6,
        'document_passages' => 8,
        'providers' => [
            'claude' => [
                'api_key' => env('ANTHROPIC_API_KEY') ?: null,
                'model' => env('ANTHROPIC_MODEL') ?: 'claude-opus-5-5',
                'base_url' => env('ANTHROPIC_BASE_URL') ?: 'https://api.anthropic.com',
                // Server-side refusal fallback (Anthropic beta); models that do
                // not support it run alone.
                'refusal_fallback' => (bool) env('ANTHROPIC_REFUSAL_FALLBACK', true),
            ],
            'openai' => [
                'api_key' => env('OPENAI_API_KEY') ?: null,
                'model' => env('OPENAI_MODEL') ?: null,
                'base_url' => env('OPENAI_BASE_URL') ?: 'https://api.openai.com/v1',
            ],
            'ollama' => [
                'model' => env('OLLAMA_MODEL') ?: null,
                'base_url' => env('OLLAMA_BASE_URL') ?: 'http://localhost:11434',
            ],
            'mock' => [
                'model' => 'mock-1',
            ],
        ],
    ],

    /*
    | Notification channels. Each channel is opt-in per deployment; providers
    | are chosen by env so a vendor can be swapped without code changes.
    */
    'notifications' => [
        'channels' => [
            // Laravel mail (MAIL_MAILER; "log" locally). Production SMTP is pending.
            'mail' => ['enabled' => (bool) env('NOTIFY_MAIL_ENABLED', true)],
            'push' => [
                'enabled' => (bool) env('NOTIFY_PUSH_ENABLED', false),
                // log (development: writes "push sent" without content) | expo (Expo push service)
                'provider' => env('NOTIFY_PUSH_PROVIDER', 'log'),
                'expo_access_token' => env('EXPO_PUSH_ACCESS_TOKEN'),
            ],
            'sms' => [
                'enabled' => (bool) env('NOTIFY_SMS_ENABLED', false),
                // log only until an SMS provider is chosen (KNOWN_ISSUES #19), e.g. msg91, twilio
                'provider' => env('NOTIFY_SMS_PROVIDER', 'log'),
            ],
            'whatsapp' => [
                'enabled' => (bool) env('NOTIFY_WHATSAPP_ENABLED', false),
                // log only until a WhatsApp Business provider is chosen, e.g. meta_cloud, gupshup
                'provider' => env('NOTIFY_WHATSAPP_PROVIDER', 'log'),
            ],
        ],
        // Channels a user gets when they have not chosen (in-app is always on).
        'defaults' => [
            'push' => true,
            'email' => true,
            'sms' => false,
            'whatsapp' => false,
        ],
        // Delivery history kept for this many days (model:prune).
        'delivery_retention_days' => (int) env('NOTIFY_DELIVERY_RETENTION_DAYS', 365),
    ],

    /*
    | Hearing reminders (Phase 07). Practices can change these in Settings
    | (reminder_settings); these are the defaults and limits.
    */
    'reminders' => [
        'advocate_days' => array_values(array_filter(array_map('intval', explode(',', (string) env('REMINDER_ADVOCATE_DAYS', '4,3'))))),
        'client_days' => array_values(array_filter(array_map('intval', explode(',', (string) env('REMINDER_CLIENT_DAYS', '2,1'))))),
        // Local time (practice timezone) at which reminders go out.
        'send_time' => env('REMINDER_SEND_TIME', '09:00'),
        'client_reminders' => (bool) env('REMINDER_CLIENTS_ENABLED', true),
        'max_offsets' => 5,
        'max_days_before' => 30,
        // Reminders claimed per scheduler run (every minute).
        'batch_size' => (int) env('REMINDER_BATCH_SIZE', 200),
    ],

    /*
    | Tasks (Phase 07).
    */
    'tasks' => [
        // Longest range the calendar may request at once (days).
        'calendar_max_days' => 62,
    ],

    /*
    | Subscriptions, complimentary access and payments (Phase 11, contract in
    | docs/SUBSCRIPTIONS.md). These are the defaults; the Super Admin changes
    | enforcement, trial, grace and reminder days from the admin portal
    | (billing_settings). While enforcement is off every advocate keeps full
    | access. Plans are created by the Super Admin, never seeded.
    */
    'subscriptions' => [
        'enforcement' => (bool) env('SUBSCRIPTIONS_ENFORCEMENT', false),
        'trial' => [
            'enabled' => (bool) env('SUBSCRIPTIONS_TRIAL_ENABLED', true),
            'days' => (int) env('SUBSCRIPTIONS_TRIAL_DAYS', 14),
        ],
        // Full access continues for this many days after a paid period ends.
        'grace_days' => (int) env('SUBSCRIPTIONS_GRACE_DAYS', 3),
        // Days before expiry on which a reminder is sent (0 = on the expiry date; Phase 17 D11).
        'reminder_days' => array_values(array_map('intval', array_filter(array_map('trim', explode(',', (string) env('SUBSCRIPTIONS_REMINDER_DAYS', '30,15,7,3,1,0'))), fn ($d) => $d !== ''))),
        // Phase 17 D11: days after expiry on which a reminder is sent, and the channels besides in-app (still filtered by
        // each advocate's preferences and the channel drivers, which stay log / test until providers are approved).
        'after_expiry_days' => array_values(array_filter(array_map('intval', explode(',', (string) env('SUBSCRIPTIONS_AFTER_EXPIRY_DAYS', '1,7'))))),
        'reminder_channels' => array_values(array_filter(array_map('trim', explode(',', (string) env('SUBSCRIPTIONS_REMINDER_CHANNELS', 'push,email,sms,whatsapp'))))),
        'currency' => env('BILLING_CURRENCY', 'INR'),
        // Calendar used for "days left" and reminder days.
        'timezone' => env('SUBSCRIPTIONS_TIMEZONE', 'Asia/Kolkata'),

        /*
        | Payment gateway of the website: none | mock | razorpay | cashfree.
        | "mock" is the development sandbox (refused in production). No
        | gateway is active by default and no paid service is used until the
        | owner approves one. Phase 17 D9: the Android and iOS apps have no
        | purchase flow (store billing is a later integration), so their
        | gateway is always "none" (docs/PAYMENT_ARCHITECTURE.md).
        */
        'gateway' => env('BILLING_GATEWAY', 'none'),
        // Phase 17 D8: verified webhook events older than this are refused (replay protection).
        'webhook_replay_window_minutes' => (int) env('BILLING_WEBHOOK_REPLAY_WINDOW_MINUTES', 1440),
        // Phase 17 D8: daily reconciliation looks at payments of the last N days.
        'reconciliation_days' => (int) env('BILLING_RECONCILIATION_DAYS', 3),
        'gateways' => [
            'mock' => [
                // Empty = derived from APP_KEY.
                'webhook_secret' => env('BILLING_MOCK_WEBHOOK_SECRET'),
            ],
            'razorpay' => [
                'key_id' => env('RAZORPAY_KEY_ID'),
                'key_secret' => env('RAZORPAY_KEY_SECRET'),
                'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
                'base_url' => env('RAZORPAY_BASE_URL', 'https://api.razorpay.com/v1'),
                'timeout' => (int) env('RAZORPAY_TIMEOUT', 15),
            ],
            // Phase 17 D8: prepared server driver, never called against the real service (no account, no keys).
            'cashfree' => [
                'client_id' => env('CASHFREE_CLIENT_ID'),
                'client_secret' => env('CASHFREE_CLIENT_SECRET'),
                'base_url' => env('CASHFREE_BASE_URL', 'https://sandbox.cashfree.com/pg'),
                'api_version' => env('CASHFREE_API_VERSION', '2023-08-01'),
                'timeout' => (int) env('CASHFREE_TIMEOUT', 15),
            ],
        ],

        'invoice' => [
            'prefix' => env('BILLING_INVOICE_PREFIX', 'INV'),
            // Empty seller name = the company name from the branding settings.
            'seller_name' => env('BILLING_SELLER_NAME'),
            'seller_address' => env('BILLING_SELLER_ADDRESS'),
            'seller_tax_id' => env('BILLING_SELLER_TAX_ID'),
            // Phase 17 D12: the Super Admin's business and tax settings override these.
            'seller_state' => env('BILLING_SELLER_STATE'),
            'tax_label' => env('BILLING_TAX_LABEL', 'Tax'),
            // No GST tax invoice is issued until the owner has verified the tax configuration.
            'tax_invoice_ready' => (bool) env('BILLING_TAX_INVOICE_READY', false),
            // Tax added on top of the plan price (0 until the owner gives the tax details).
            'tax_percent' => (float) env('BILLING_TAX_PERCENT', 0),
        ],

        // Largest data export (records per list) for one request.
        'export_max_records' => (int) env('BILLING_EXPORT_MAX_RECORDS', 5000),

        // Phase 17 group A (docs/SUBSCRIPTION_MANAGEMENT.md): defaults until the Super Admin saves the settings.
        'free_launch' => [
            'enabled' => (bool) env('SUBSCRIPTIONS_FREE_LAUNCH', false),
            'plans_visible' => (bool) env('SUBSCRIPTIONS_PLANS_VISIBLE', true),
            'purchases_enabled' => (bool) env('SUBSCRIPTIONS_PURCHASES_ENABLED', true),
            // Days before the paid-mode start on which advocates get a notice.
            'notice_days' => array_values(array_filter(array_map('intval', explode(',', (string) env('SUBSCRIPTIONS_PAID_MODE_NOTICE_DAYS', '30,7,1'))))),
        ],
        // Upgrade proration: none | credit_unused.
        'proration_policy' => env('SUBSCRIPTIONS_PRORATION', 'none'),
    ],

    /*
    | Court tracking (Phase 12, contract in docs/COURT_TRACKER.md). There is
    | no free official court data API open to a private product today, so
    | court data is entered by hand and the live court room board is reported
    | by advocates. A provider is only ever a service the owner is authorized
    | to use: nothing here scrapes a court website or works around a CAPTCHA.
    | The Super Admin enables providers and changes the board settings from
    | the admin portal (court_data_providers, court_settings).
    */
    'courts' => [
        // Court days and "today" on the board are calendar days in this timezone.
        'timezone' => env('COURT_TIMEZONE', 'Asia/Kolkata'),
        // Who may report to the court room board: all (every advocate, unless blocked) | approved (only approved advocates).
        'reporting_mode' => env('COURT_REPORTING_MODE', 'all'),
        // Tell an advocate when the court room is this many items (or fewer) before their matter.
        'approaching_items' => (int) env('COURT_APPROACHING_ITEMS', 5),
        // A board report older than this many minutes is shown as "may be out of date".
        'stale_minutes' => (int) env('COURT_STALE_MINUTES', 30),
        // Wait this long before the same case can be refreshed from a provider again.
        'refresh_cooldown_seconds' => (int) env('COURT_REFRESH_COOLDOWN', 60),
        'providers' => [
            // A JSON API the owner has been given access to (see the contract document). Never enabled by default.
            'authorized_api' => [
                'base_url' => env('COURT_API_BASE_URL'),
                'api_key' => env('COURT_API_KEY'),
                'timeout' => (int) env('COURT_API_TIMEOUT', 15),
            ],
            'mock' => [],
        ],
        // Official public services an advocate can open or use by hand. Links only: never fetched by the server.
        'official' => [
            'cnr_search_url' => env('COURT_OFFICIAL_CNR_URL', 'https://services.ecourts.gov.in/ecourtindia_v6/'),
            'high_court_url' => env('COURT_OFFICIAL_HC_URL', 'https://hcservices.ecourts.gov.in/hcservices/main.php'),
            'cause_list_url' => env('COURT_OFFICIAL_CAUSE_LIST_URL', 'https://services.ecourts.gov.in/ecourtindia_v6/?p=cause_list/index'),
            'sms_number' => env('COURT_OFFICIAL_SMS_NUMBER', '9766899899'),
            'sms_prefix' => env('COURT_OFFICIAL_SMS_PREFIX', 'ECOURTS'),
        ],
    ],

    /*
    | Advocate network and case referrals (Phase 13, contract in
    | docs/NETWORK_AND_FINANCE.md). Profiles are seen only by signed-in
    | advocates and only once their owner lists them; a referral carries what
    | its sender wrote and copies of the files the sender chose.
    */
    'network' => [
        // Connection requests one advocate may send in a day.
        'daily_requests' => (int) env('NETWORK_DAILY_REQUESTS', 30),
        // Days before a rejected request may be sent again to the same advocate.
        'rerequest_days' => (int) env('NETWORK_REREQUEST_DAYS', 30),
        // Referrals one advocate may send in a day.
        'daily_referrals' => (int) env('NETWORK_DAILY_REFERRALS', 20),
        // Files per referral, and entries per list on a profile.
        'referral_max_files' => (int) env('NETWORK_REFERRAL_MAX_FILES', 10),
        'profile_max_items' => 12,
        'photo_max_mb' => (int) env('NETWORK_PHOTO_MAX_MB', 2),
    ],

    /*
    | Client fees, income and expenses (Phase 13). A record of what clients
    | owe and paid: no payment gateway is involved and no money moves through
    | the platform. Amounts are integer minor units.
    */
    'finance' => [
        'currency' => env('FINANCE_CURRENCY', 'INR'),
        // Defaults of a practice's own settings (finance_settings).
        'invoice_prefix' => env('FINANCE_INVOICE_PREFIX', 'INV'),
        'receipt_prefix' => env('FINANCE_RECEIPT_PREFIX', 'RCT'),
        'default_due_days' => (int) env('FINANCE_DEFAULT_DUE_DAYS', 15),
        // Days before the due date on which the client is reminded (0 = on the due date).
        'reminder_days' => array_map('intval', array_filter(explode(',', (string) env('FINANCE_REMINDER_DAYS', '3,0')), 'strlen')),
        // Days between reminders after the due date (0 = none).
        'overdue_reminder_every' => (int) env('FINANCE_OVERDUE_REMINDER_EVERY', 7),
        // Bills and receipts per income or expense entry.
        'entry_max_files' => (int) env('FINANCE_ENTRY_MAX_FILES', 5),
        // Largest amount of one fee line, payment or entry, in minor units (default 10 crore rupees).
        'max_amount_minor' => (int) env('FINANCE_MAX_AMOUNT_MINOR', 100000000000),
    ],

    /*
    | Messaging, groups and community (Phase 14, docs/MESSAGING_AND_COMMUNITY.md). Files are stored
    | privately and streamed after the membership check; real-time delivery uses Laravel Reverb.
    */
    'messaging' => [
        'disk' => env('MESSAGES_DISK', env('DOCUMENTS_DISK', 'documents')),
        'max_upload_mb' => (int) env('MESSAGES_MAX_UPLOAD_MB', 20),
        'max_files' => (int) env('MESSAGES_MAX_FILES', 5),
        'max_length' => (int) env('MESSAGES_MAX_LENGTH', 4000),
        // Minutes after sending during which the sender may edit a message.
        'edit_minutes' => (int) env('MESSAGES_EDIT_MINUTES', 60),
        'voice_max_seconds' => (int) env('MESSAGES_VOICE_MAX_SECONDS', 300),
        // Seconds after the last activity during which a person counts as online.
        'online_seconds' => (int) env('MESSAGES_ONLINE_SECONDS', 90),
        'group_max_members' => (int) env('GROUPS_MAX_MEMBERS', 256),
        'daily_groups' => (int) env('GROUPS_DAILY_CREATE', 10),
        'daily_new_conversations' => (int) env('MESSAGES_DAILY_NEW_CONVERSATIONS', 50),
        'forward_max' => (int) env('MESSAGES_FORWARD_MAX', 5),
        'reactions' => ['👍', '❤️', '😂', '😮', '🙏', '✅'],
        // Extension => MIME types accepted for it (checked against the file's content).
        'types' => [
            'jpg' => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png' => ['image/png'],
            'webp' => ['image/webp'],
            'pdf' => ['application/pdf'],
            'doc' => ['application/msword', 'application/vnd.ms-office', 'application/octet-stream'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
            'xls' => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/octet-stream'],
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
            'txt' => ['text/plain'],
            // Voice messages: WebM/Opus from browsers, M4A/AAC from phones.
            'webm' => ['audio/webm', 'video/webm'],
            'ogg' => ['audio/ogg', 'video/ogg', 'application/ogg'],
            'm4a' => ['audio/mp4', 'audio/x-m4a', 'audio/m4a', 'video/mp4', 'audio/aac'],
            'mp3' => ['audio/mpeg', 'audio/mp3'],
            'aac' => ['audio/aac', 'audio/x-hx-aac-adts', 'audio/x-aac'],
        ],
        'audio' => ['webm', 'ogg', 'm4a', 'mp3', 'aac'],
    ],

    'community' => [
        'max_title' => 200,
        'max_body' => (int) env('COMMUNITY_MAX_BODY', 10000),
        'max_comment' => (int) env('COMMUNITY_MAX_COMMENT', 2000),
        'max_files' => (int) env('COMMUNITY_MAX_FILES', 4),
        'hourly_posts' => (int) env('COMMUNITY_HOURLY_POSTS', 10),
        'hourly_comments' => (int) env('COMMUNITY_HOURLY_COMMENTS', 60),
        'daily_reports' => (int) env('COMMUNITY_DAILY_REPORTS', 20),
        // Trending: activity in the last N days, newer activity weighs more.
        'trending_days' => (int) env('COMMUNITY_TRENDING_DAYS', 7),
    ],

    /*
    | Universal search (Phase 15): database LIKE queries over the modules the person can open
    | (no external search service). Results per group without a type, page sizes, rate limit.
    */
    'search' => [
        'min_length' => 2,
        'max_length' => 100,
        'group_size' => 5,
        'per_page' => 10,
        'max_per_page' => 25,
        'per_minute' => (int) env('SEARCH_PER_MINUTE', 60),
    ],

    /*
    | Super Admin console (Phase 16, docs/ADMIN_SECURITY.md). The admin session is separate from the
    | advocate / client session; sensitive actions ask for the password again.
    */
    'admin' => [
        'session_idle_minutes' => (int) env('ADMIN_SESSION_IDLE_MINUTES', 30),
        'reauth_minutes' => (int) env('ADMIN_REAUTH_MINUTES', 10),
        'invitation_ttl_days' => (int) env('ADMIN_INVITATION_TTL_DAYS', 7),
        'timezone' => env('PLATFORM_TIMEZONE', 'Asia/Kolkata'),
        'per_minute' => (int) env('ADMIN_API_PER_MINUTE', 240),
        'export_max_rows' => (int) env('ADMIN_EXPORT_MAX_ROWS', 10000),
        // Phase 19 (D1, D2): two-factor codes for every console admin. `required` can be false only in local / testing
        // (App\Services\Admin\TwoFactor\TwoFactor::required() ignores false anywhere else).
        'two_factor' => [
            'required' => (bool) env('ADMIN_TWO_FACTOR_REQUIRED', true),
            'issuer' => env('ADMIN_TWO_FACTOR_ISSUER') ?: env('BRAND_APP_NAME', env('APP_NAME', 'LegalWorkspace')),
            // How long the step between the password and the code stays open.
            'pending_minutes' => (int) env('ADMIN_TWO_FACTOR_PENDING_MINUTES', 10),
            'recovery_codes' => 10,
            // Wrong codes in a row after which authenticator codes are refused (423 `two_factor_locked`) until a recovery code is
            // used or the admin's two-factor is reset (Owner Admin or `legalworkspace:reset-admin-two-factor`).
            'lock_after_failures' => max(3, (int) env('ADMIN_TWO_FACTOR_LOCK_AFTER_FAILURES', 10)),
        ],
    ],

    /*
    | Phase 19 (D3, D4): website sessions and suspicious sign-in alerts. The thresholds are defaults: the console edits
    | them in the app settings group `security` (App\Services\Security\SecuritySettings reads the setting first).
    */
    'security' => [
        'new_device_days' => (int) env('SECURITY_NEW_DEVICE_DAYS', 90),
        'failed_account_threshold' => (int) env('SECURITY_FAILED_ACCOUNT_THRESHOLD', 10),
        'failed_window_minutes' => (int) env('SECURITY_FAILED_WINDOW_MINUTES', 15),
        'failed_network_threshold' => (int) env('SECURITY_FAILED_NETWORK_THRESHOLD', 30),
        'two_factor_failure_threshold' => (int) env('SECURITY_TWO_FACTOR_FAILURE_THRESHOLD', 5),
        // A session's "last seen" is written at most this often.
        'session_touch_minutes' => (int) env('SECURITY_SESSION_TOUCH_MINUTES', 5),
    ],

    // Phase 16 module groups: each group keeps its settings inside its own block.
    'people' => [
        // group A: advocates, verification, clients, deletion requests
        // Manual advocate verification (D6): files on a private disk (VERIFICATION_DISK: `verification` or `s3`), streamed
        // after the access check. Types: extension => accepted real content types.
        'verification' => [
            'disk' => env('VERIFICATION_DISK', 'verification'),
            'max_documents' => (int) env('VERIFICATION_MAX_DOCUMENTS', 5),
            'max_file_mb' => (int) env('VERIFICATION_MAX_FILE_MB', 10),
            'types' => [
                'pdf' => ['application/pdf'],
                'jpg' => ['image/jpeg'],
                'jpeg' => ['image/jpeg'],
                'png' => ['image/png'],
                'webp' => ['image/webp'],
            ],
            'submissions_per_hour' => (int) env('VERIFICATION_SUBMISSIONS_PER_HOUR', 10),
        ],
        'deletion' => [
            'requests_per_hour' => (int) env('ACCOUNT_DELETION_REQUESTS_PER_HOUR', 5),
        ],
        'bulk_max' => 100,
        'sign_in_events' => 20,
    ],
    'platform' => [
        // group B: feature control, complimentary access, AI management
        // AI limit check (docs/AI_MANAGEMENT.md): how long a turn waits for the per-user lock, and how long a held request
        // slot counts if its turn never finishes (a crashed process).
        'ai_lock_wait_seconds' => (int) env('AI_USAGE_LOCK_WAIT_SECONDS', 5),
        'ai_reservation_minutes' => (int) env('AI_USAGE_RESERVATION_MINUTES', 10),
        // Provider base URLs an admin sets: resolve host names and refuse private / local / metadata addresses.
        'ai_endpoint_dns_check' => (bool) env('AI_ENDPOINT_DNS_CHECK', true),
        // Provider health (from ai_requests): default range in days.
        'ai_health_days' => (int) env('AI_HEALTH_DAYS', 7),
    ],
    'content' => [
        // group C: announcements, support tickets, feedback, CMS pages
        'announcements' => [
            // Users per notification job when an announcement is published with "notify" (one job per chunk).
            'notify_chunk' => (int) env('ANNOUNCEMENTS_NOTIFY_CHUNK', 200),
            'max_title' => 200,
            'max_body' => (int) env('ANNOUNCEMENTS_MAX_BODY', 5000),
        ],
        'support' => [
            // Private disk for ticket attachments (config/filesystems.php `support`, or s3).
            'disk' => env('SUPPORT_DISK', 'support'),
            'max_files' => (int) env('SUPPORT_MAX_FILES', 3),
            'max_upload_mb' => (int) env('SUPPORT_MAX_UPLOAD_MB', 10),
            // Days after resolution during which the requester may reopen a ticket.
            'reopen_days' => (int) env('SUPPORT_REOPEN_DAYS', 7),
            'max_subject' => 200,
            'max_message' => (int) env('SUPPORT_MAX_MESSAGE', 5000),
            // Extension => MIME types accepted for it (checked against the file's content): images and PDF only.
            'types' => [
                'jpg' => ['image/jpeg'],
                'jpeg' => ['image/jpeg'],
                'png' => ['image/png'],
                'webp' => ['image/webp'],
                'pdf' => ['application/pdf'],
            ],
        ],
        'feedback' => [
            'max_title' => 200,
            'max_description' => (int) env('FEEDBACK_MAX_DESCRIPTION', 5000),
            'max_response' => 5000,
        ],
        'cms' => [
            'max_body' => (int) env('CMS_MAX_BODY', 100000),
            // Cache-Control max-age (seconds) of the public page endpoints.
            'public_cache_seconds' => (int) env('CMS_PUBLIC_CACHE_SECONDS', 300),
        ],
    ],
    'community_admin' => [
        // group D: moderation additions, legal library workflow, court master
        // Appeals against moderation decisions: at most this many new appeals per person in 24 hours.
        'appeals_per_day' => (int) env('MODERATION_APPEALS_PER_DAY', 5),
        // Longest range of the moderator activity report, in days.
        'activity_max_days' => (int) env('MODERATION_ACTIVITY_MAX_DAYS', 366),
        // A bulk import preview (legal library JSON, court CSV) can be committed for this many minutes.
        'import_preview_minutes' => (int) env('ADMIN_IMPORT_PREVIEW_MINUTES', 60),
        // India Code material may not be reproduced without written permission (docs/LEGAL_KNOWLEDGE_BASE.md). The import
        // preview refuses act text whose source is India Code until the owner has that permission and sets this to true.
        'india_code_text_permitted' => (bool) env('LEGAL_INDIA_CODE_TEXT_PERMITTED', false),
        'courts_csv_max_rows' => (int) env('COURTS_CSV_MAX_ROWS', 2000),
        'courts_csv_max_kb' => (int) env('COURTS_CSV_MAX_KB', 1024),
    ],

    /*
    | Phase 17 group D1: usage analytics, AI cost and business expenses (docs/BUSINESS_ANALYTICS.md,
    | docs/AI_COST_MANAGEMENT.md). Tracking buffers in the cache and is written by `legalworkspace:flush-usage-analytics`
    | (needs a shared cache store: redis or database).
    */
    'analytics' => [
        'tracking_enabled' => (bool) env('ANALYTICS_TRACKING_ENABLED', true),
        'timezone' => env('PLATFORM_TIMEZONE', 'Asia/Kolkata'),
        // Days kept of user_activity_days, feature_usage_users and feature_usage_daily (pruned daily).
        'retention_days' => (int) env('ANALYTICS_RETENTION_DAYS', 400),
        // Breakdown groups (state, plan, cohort) smaller than this are merged into "other" / suppressed.
        'min_group_size' => (int) env('ANALYTICS_MIN_GROUP_SIZE', 3),
        // Currency of AI prices, infrastructure estimates and the profitability figures.
        'currency' => strtoupper((string) env('ANALYTICS_CURRENCY', 'INR')),
        'max_range_days' => (int) env('ANALYTICS_MAX_RANGE_DAYS', 400),
        'cohort_weeks' => (int) env('ANALYTICS_COHORT_WEEKS', 8),
        // Payment gateways whose rows are test / sandbox data (counted separately, never as revenue).
        'test_gateways' => $csv(env('ANALYTICS_TEST_GATEWAYS'), ['mock']),
    ],

    // Phase 17 group D2: scheduled business reports (docs/SCHEDULED_REPORTS.md). Files only on a private disk.
    'reports' => [
        'disk' => env('REPORTS_DISK', 'reports'),
        'max_recipients' => (int) env('REPORTS_MAX_RECIPIENTS', 20),
        'default_time' => env('REPORTS_DEFAULT_TIME', '07:00'),
    ],

    /*
    | Phase 17 group C: platform growth referrals and non-cash rewards (docs/REFERRAL_AND_REWARDS.md). The program itself
    | (on / off, rewards, qualification, limits, dates) is a Super Admin setting in `referral_settings`, off by default.
    */
    'referrals' => [
        // Share link: <frontend.app_url><register_path>?ref=CODE
        'register_path' => '/'.ltrim((string) env('REFERRAL_REGISTER_PATH', '/register'), '/'),
        'code_length' => max(6, min(16, (int) env('REFERRAL_CODE_LENGTH', 8))),
        // Registered referrals checked per run of legalworkspace:qualify-referrals.
        'qualify_batch' => (int) env('REFERRAL_QUALIFY_BATCH', 500),
    ],

    /*
    | Phase 19 group B2: system operations (docs/SYSTEM_OPERATIONS.md, docs/BACKUPS.md). Health checks, backups, error monitoring
    | and storage. Rate limits, upload limits, security thresholds and the backup schedule are app settings (AppSettings groups
    | `rate_limits`, `uploads`, `security`, `backups`); the values here are their defaults and fallbacks.
    */
    'system' => [
        'health' => [
            // Days of health_check_runs kept (legalworkspace:prune-system-records).
            'retention_days' => (int) env('SYSTEM_HEALTH_RETENTION_DAYS', 30),
            // Scheduler heartbeat age (minutes) before the check warns / is critical.
            'heartbeat_warning_minutes' => (int) env('SYSTEM_HEARTBEAT_WARNING_MINUTES', 3),
            'heartbeat_critical_minutes' => (int) env('SYSTEM_HEARTBEAT_CRITICAL_MINUTES', 15),
            // Free space of the storage volume (percent) below which the check warns / is critical.
            'disk_warning_percent' => (int) env('SYSTEM_DISK_WARNING_PERCENT', 15),
            'disk_critical_percent' => (int) env('SYSTEM_DISK_CRITICAL_PERCENT', 5),
            // Queue: oldest pending job (minutes) before a warning; failed jobs in 24 hours for a warning / critical.
            'queue_stale_minutes' => (int) env('SYSTEM_QUEUE_STALE_MINUTES', 15),
            'failed_jobs_warning' => (int) env('SYSTEM_FAILED_JOBS_WARNING', 1),
            'failed_jobs_critical' => (int) env('SYSTEM_FAILED_JOBS_CRITICAL', 25),
            // Last successful backup age (hours) before a warning / critical (only while backups are on).
            'backup_warning_hours' => (int) env('SYSTEM_BACKUP_WARNING_HOURS', 26),
            'backup_critical_hours' => (int) env('SYSTEM_BACKUP_CRITICAL_HOURS', 72),
            // Error occurrences in the last hour that make the errors check critical (any new group is a warning).
            'errors_critical_per_hour' => (int) env('SYSTEM_ERRORS_CRITICAL_PER_HOUR', 50),
            // Real-time server probe (a TCP connect only). Host 0.0.0.0 is probed on 127.0.0.1.
            'reverb_timeout_seconds' => (float) env('SYSTEM_REVERB_TIMEOUT_SECONDS', 1.0),
        ],
        'backups' => [
            'disk' => env('BACKUP_DISK', 'backups'),
            // Defaults of the app settings group `backups` (the console changes them).
            'enabled' => (bool) env('BACKUP_ENABLED', true),
            'hour' => (int) env('BACKUP_HOUR', 2),
            'retention_days' => (int) env('BACKUP_RETENTION_DAYS', 14),
            // The newest successful backups of each type kept whatever their age (never fewer, even when later runs fail).
            'keep_minimum' => (int) env('BACKUP_KEEP_MINIMUM', 3),
            'include_files' => (bool) env('BACKUP_INCLUDE_FILES', false),
            // Database connection to back up (empty = the default connection).
            'connection' => env('BACKUP_DB_CONNECTION') ?: null,
            // MySQL: path of the mysqldump binary (empty = looked up on PATH). Without it a MySQL backup fails honestly.
            'mysqldump_path' => env('BACKUP_MYSQLDUMP_PATH') ?: null,
            'timeout_seconds' => (int) env('BACKUP_TIMEOUT_SECONDS', 1800),
            // Private disks archived when `include_files` is on (local disks only).
            'file_disks' => $csv(env('BACKUP_FILE_DISKS'), ['documents', 'verification', 'support', 'reports']),
            'timezone' => env('PLATFORM_TIMEZONE', 'Asia/Kolkata'),
        ],
        'errors' => [
            // Capture server exceptions into error_groups (normal logging continues either way).
            'capture' => (bool) env('SYSTEM_ERROR_CAPTURE', true),
            'retention_days' => (int) env('SYSTEM_ERROR_RETENTION_DAYS', 30),
            // Minutes between two notifications about the same error group.
            'notify_every_minutes' => (int) env('SYSTEM_ERROR_NOTIFY_MINUTES', 60),
            // Most occurrences stored per group per hour (the count keeps rising after that).
            'occurrences_per_hour' => (int) env('SYSTEM_ERROR_OCCURRENCES_PER_HOUR', 100),
            // Most new website / app crash-report groups per hour (public endpoint; later new ones are dropped).
            'client_new_groups_per_hour' => (int) env('SYSTEM_ERROR_CLIENT_NEW_GROUPS_PER_HOUR', 100),
        ],
        'storage' => [
            // Private disks compared with their records by legalworkspace:storage-scan (report only, nothing deleted).
            'scan_disks' => $csv(env('STORAGE_SCAN_DISKS'), ['documents', 'verification', 'support', 'reports']),
            'largest_practices' => (int) env('STORAGE_LARGEST_PRACTICES', 10),
        ],
    ],

];
