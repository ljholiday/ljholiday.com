<?php

declare(strict_types=1);

// Deployment values enter the application here and nowhere else.
$env = static function (string $key, ?string $default = null): ?string {
    $value = $_ENV[$key] ?? $_SERVER[$key] ?? $default;

    return is_string($value) ? $value : $default;
};

$boolean = static fn (string $key, bool $default): bool => filter_var(
    $env($key, $default ? 'true' : 'false'),
    FILTER_VALIDATE_BOOL,
);

return [
    'app' => [
        'name' => $env('APP_NAME', 'Lonn Holiday'),
        'environment' => $env('APP_ENV', 'production'),
        'debug' => $boolean('APP_DEBUG', false),
        'url' => rtrim((string) $env('APP_URL', 'http://localhost'), '/'),
    ],
    'paths' => [
        'root' => BASE_PATH,
        'templates' => BASE_PATH . '/templates',
        'storage' => BASE_PATH . '/storage',
    ],
    'database' => [
        'host' => $env('DB_HOST', '127.0.0.1'),
        'port' => $env('DB_PORT', '3306'),
        'name' => $env('DB_DATABASE', 'ljholiday'),
        'user' => $env('DB_USERNAME', 'ljholiday'),
        'password' => $env('DB_PASSWORD', ''),
        'charset' => $env('DB_CHARSET', 'utf8mb4'),
        // Shared hosting commonly prefixes database names with the hosting account name
        // (e.g. "acct_ljholiday"). Migrations refuse to run outside this pattern; override
        // it per environment if a deployment's real database name does not fit it.
        'migration_name_pattern' => $env('DB_MIGRATION_NAME_PATTERN', '/^(?:[a-z0-9_]+_)?ljholiday$/i'),
    ],
    'commerce' => [
        'checkout_enabled' => $boolean('CHECKOUT_ENABLED', false),
        'stripe_key' => $env('STRIPE_SECRET_KEY', ''),
        'stripe_webhook_secret' => $env('STRIPE_WEBHOOK_SECRET', ''),
        'stripe_checkout_origin' => $env('STRIPE_CHECKOUT_ORIGIN', 'https://checkout.stripe.com'),
        // Loopback-only: points Stripe API calls at a local test fixture instead of stripe.com.
        'stripe_mock_url' => $env('STRIPE_MOCK_URL', ''),
        // Independent of CHECKOUT_ENABLED and of APP_ENV: until this is explicitly true,
        // StripeGateway refuses to use any key that is not itself test-mode-prefixed, so a
        // production deployment can run with real traffic while commerce stays in test mode
        // until the owner separately authorizes live Stripe provisioning and payment.
        'live_authorized' => $boolean('COMMERCE_LIVE_AUTHORIZED', false),
    ],
    // Provenance Disclosure (provenancedisclosure.com) is a fully separate application with its
    // own Stripe configuration; whether it is actually the same Stripe account as LJHoliday's is
    // an open question (identical in kind to Shelfpress's own), resolved the same way: searching
    // for its metadata.store_product is a safe no-op if the accounts differ.
    'provenance_disclosure' => [
        'stripe_key' => $env('PROVENANCE_DISCLOSURE_STRIPE_SECRET_KEY', ''),
        'stripe_mock_url' => $env('PROVENANCE_DISCLOSURE_STRIPE_MOCK_URL', ''),
        'live_authorized' => $boolean('COMMERCE_LIVE_AUTHORIZED', false),
    ],
    'communications' => [
        'outbound_enabled' => $boolean('OUTBOUND_MAIL_ENABLED', false),
        'identities' => [
            'sales' => $env('MAIL_IDENTITY_SALES', 'sales@ljholiday.com'),
            'support' => $env('MAIL_IDENTITY_SUPPORT', 'support@ljholiday.com'),
            'info' => $env('MAIL_IDENTITY_INFO', 'info@ljholiday.com'),
        ],
        // Local integration only: writes .eml files here instead of calling mail(). Leave
        // blank in production.
        'mail_spool' => $env('MAIL_SPOOL', ''),
        'mail_envelope_from' => $env('MAIL_ENVELOPE_FROM', ''),
        // Owner reporting (OwnerNotificationService), independent of OUTBOUND_MAIL_ENABLED and
        // of suspension: operational visibility, not autonomous correspondence. Blank means no
        // owner address is configured yet -- notifications are silently skipped, not an error.
        'owner_notification_email' => $env('OWNER_NOTIFICATION_EMAIL', ''),
        'imap' => [
            'host' => $env('IMAP_HOST', ''),
            'port' => (int) $env('IMAP_PORT', '993'),
            'tls' => $boolean('IMAP_TLS', true),
            'username' => $env('IMAP_USERNAME', ''),
            'password' => $env('IMAP_PASSWORD', ''),
            'mailbox' => $env('IMAP_MAILBOX', 'INBOX'),
        ],
    ],
    // Reasoning model configuration, following mind.elonn.com's tier architecture (no runtime
    // dependency on it -- ModelRouter/ModelTier are LJHoliday's own independent implementation
    // of the same pattern). Three tiers -- frontier, cheap, in_house -- each independently
    // configure their own provider, model, availability and per-million token pricing;
    // provider credentials (below) are shared across tiers. Only frontier is enabled by
    // default. Frontier falls back to the legacy AI_API_KEY / AI_MODEL / AI_MAX_TOKENS /
    // AI_INPUT_PRICE_CENTS_PER_1K / AI_OUTPUT_PRICE_CENTS_PER_1K keys when its own
    // MODEL_FRONTIER_* keys are unset, so an existing deployment's configuration keeps
    // working unchanged.
    'model' => [
        'timeout_seconds' => (int) $env('MODEL_TIMEOUT_SECONDS', '180'),
        'output_tokens' => (int) $env('MODEL_OUTPUT_TOKENS', $env('AI_MAX_TOKENS', '8192')),
        // A conservative, provider-agnostic worst-case token count per attached image, used
        // only to reserve budget before a call (AiProvider::estimateMaxCostCents()) -- the
        // real, settled cost of a call that actually used an image still comes from the
        // provider's own reported usage, never from this estimate. No publicly documented
        // image-tokenization formula exists for this deployment's configured model, so this is
        // deliberately a round, conservative placeholder rather than a fabricated precise one.
        'image_tokens_per_image' => (int) $env('MODEL_IMAGE_TOKENS_PER_IMAGE', '1500'),
        'anthropic' => [
            'api_key' => $env('ANTHROPIC_API_KEY', $env('AI_API_KEY', '')),
            // Loopback-only, for tests/agent.php. Leave as the real API origin in production.
            'base_url' => $env('ANTHROPIC_API_BASE', $env('AI_API_BASE', 'https://api.anthropic.com')),
        ],
        'openai' => [
            'api_key' => $env('OPENAI_API_KEY', ''),
            'base_url' => $env('OPENAI_API_BASE', 'https://api.openai.com'),
        ],
        'ollama' => [
            'url' => rtrim((string) $env('OLLAMA_URL', 'http://127.0.0.1:11434'), '/'),
        ],
        // Issue #81: the in_house tier's "integrate Ollama" provider, backed by
        // lonnholiday.com's shared inference resource registry rather than a direct local
        // Ollama call -- LJHoliday is one authorized consumer of a resource it has no
        // ownership of, identified only by its own bearer token.
        'inference_registry' => [
            'url' => rtrim((string) $env('INFERENCE_REGISTRY_URL', ''), '/'),
            'token' => $env('INFERENCE_REGISTRY_TOKEN', ''),
            'claim_timeout_seconds' => (int) $env('INFERENCE_REGISTRY_CLAIM_TIMEOUT_SECONDS', '15'),
            'result_timeout_seconds' => (int) $env('INFERENCE_REGISTRY_RESULT_TIMEOUT_SECONDS', '90'),
        ],
        'tiers' => [
            'frontier' => ljholiday_model_tier_config('FRONTIER', true),
            'cheap' => ljholiday_model_tier_config('CHEAP', false),
            'in_house' => ljholiday_model_tier_config('IN_HOUSE', false),
        ],
    ],
    // Commercial research: provider-independent -- BraveSearchProvider is one implementation
    // of the SearchProvider interface, against Brave's own documented Web Search API shape.
    'research' => [
        'search_api_key' => $env('SEARCH_API_KEY', ''),
        // Loopback-only, for tests/research.php and tests/e2e.php. Leave as the real API
        // origin everywhere else.
        'search_api_base' => $env('SEARCH_API_BASE', 'https://api.search.brave.com'),
        // What one search query actually costs against the configured plan, in cents. 0 is a
        // real, honest value for a free-tier plan, not a placeholder -- whatever this is set
        // to is reserved against both budget ceilings before every query, the same discipline
        // AI inference already uses, so research spending can never bypass the operating
        // budget by running outside that reservation.
        'cost_cents_per_query' => (float) $env('SEARCH_COST_CENTS_PER_QUERY', '0'),
        // Loopback-only, for tests/agent.php and tests/e2e.php, which retrieve a search
        // result's own page from a local fixture. Disables PageContentFetcher's SSRF
        // protection entirely -- must never be true outside a test process; bin/console
        // preflight fails outright if this is ever set in a real environment's configuration.
        'allow_private_hosts' => $boolean('PAGE_FETCHER_ALLOW_PRIVATE_HOSTS', false),
        // Google's PageSpeed Insights (Lighthouse) API: structured performance/accessibility/
        // SEO/best-practices scores plus a real rendered screenshot, for a URL the agent names
        // -- its own public pages or a competitor's. Free at low volume; a key raises the
        // quota but is not required. Google's own infrastructure fetches the target URL, not
        // this server, so PageContentFetcher's SSRF defenses do not apply here.
        'pagespeed_api_key' => $env('PAGESPEED_API_KEY', ''),
        // Loopback-only, for tests/site_presentation.php and tests/e2e.php. Leave as the real
        // API origin everywhere else.
        'pagespeed_api_base' => $env('PAGESPEED_API_BASE', 'https://www.googleapis.com'),
        // What one inspection actually costs against the configured plan, in cents. 0 is a
        // real, honest value for PageSpeed Insights' free tier, not a placeholder -- the same
        // reserve-before-call discipline as every other paid capability, so this can be
        // repointed at a paid provider later without any architectural change.
        'website_inspection_cost_cents_per_call' => (float) $env('WEBSITE_INSPECTION_COST_CENTS_PER_CALL', '0'),
    ],
    // The admin dashboard's own authentication, isolated from everything else in the
    // application: a single owner password (hashed, never the plaintext), a /admin-scoped PHP
    // session, and IP-based login rate limiting. No accounts system, no roles -- one owner.
    'admin' => [
        // password_hash() output (e.g. from `php -r "echo password_hash('...', PASSWORD_DEFAULT);"`),
        // never the plaintext password itself. Blank means the admin dashboard cannot be logged
        // into at all -- the correct, fail-closed default before this is provisioned.
        'password_hash' => $env('ADMIN_PASSWORD_HASH', ''),
        'session_idle_minutes' => (int) $env('ADMIN_SESSION_IDLE_MINUTES', '30'),
        'session_absolute_hours' => (int) $env('ADMIN_SESSION_ABSOLUTE_HOURS', '12'),
        'login_max_attempts' => (int) $env('ADMIN_LOGIN_MAX_ATTEMPTS', '5'),
        'login_lockout_minutes' => (int) $env('ADMIN_LOGIN_LOCKOUT_MINUTES', '15'),
    ],
    // Organic customer acquisition (Phase 12): platform adapters, social listening,
    // campaigns. api_bases overrides are loopback-only, for tests/acquisition.php's
    // fixtures -- every default inside PlatformAdapterRegistry is the platform's real,
    // documented API origin.
    'acquisition' => [
        // What one search/listening call against a given platform actually costs, in cents --
        // 0 is the real, honest value for every platform here except X, which has no free
        // tier for new developers at all (see docs/acquisition-platforms.md). Reserved against
        // the same operating-budget ceilings every other billable capability already uses,
        // before the platform is ever called, exactly like research.cost_cents_per_query.
        'listening_cost_cents_per_call' => [
            'bluesky' => 0.0,
            'mastodon' => 0.0,
            'reddit' => 0.0,
            'forum' => 0.0,
            'youtube' => 0.0,
            'x' => (float) $env('X_SEARCH_COST_CENTS_PER_CALL', '0.5'),
        ],
        'api_bases' => [
            'bluesky' => $env('BLUESKY_API_BASE', ''),
            'reddit_api' => $env('REDDIT_API_BASE', ''),
            'reddit_auth' => $env('REDDIT_AUTH_BASE', ''),
            'facebook' => $env('FACEBOOK_API_BASE', ''),
            'instagram' => $env('INSTAGRAM_API_BASE', ''),
            'pinterest' => $env('PINTEREST_API_BASE', ''),
            'youtube' => $env('YOUTUBE_API_BASE', ''),
            'linkedin' => $env('LINKEDIN_API_BASE', ''),
            'x' => $env('X_API_BASE', ''),
        ],
    ],
    // Issue #83: the engineering functional area's own registry client, talking to
    // lonnholiday.com's shared engineering job queue -- two physically separate token/URL
    // pairs, one per queue, exactly mirroring that resource's own sandbox/deploy separation.
    // This application itself holds neither a GitHub credential nor SSH access: it only ever
    // submits a job and reads a job's own status back.
    'engineering_registry' => (static function () use ($env): array {
        $base = rtrim((string) $env('ENGINEERING_REGISTRY_URL', ''), '/');

        return [
            'sandbox_url' => $base !== '' ? $base . '/sandbox' : '',
            'sandbox_token' => $env('ENGINEERING_SANDBOX_CONSUMER_TOKEN', ''),
            'deploy_url' => $base !== '' ? $base . '/deploy' : '',
            'deploy_token' => $env('ENGINEERING_DEPLOY_CONSUMER_TOKEN', ''),
        ];
    })(),
];

/**
 * One reasoning tier's configuration: MODEL_{TIER}_ENABLED / _PROVIDER / _NAME /
 * _INPUT_PRICE_PER_MILLION / _CACHED_INPUT_PRICE_PER_MILLION / _OUTPUT_PRICE_PER_MILLION.
 * Frontier alone falls back to the legacy single-model keys this application used before
 * tiers existed, so an already-configured deployment keeps working unchanged.
 *
 * @return array{enabled: bool, provider: string, name: string, input_price_per_million: float,
 *     cached_input_price_per_million: ?float, output_price_per_million: float}
 */
function ljholiday_model_tier_config(string $tier, bool $enabledDefault): array
{
    $prefix = 'MODEL_' . $tier . '_';
    $isFrontier = $tier === 'FRONTIER';

    $providerFallback = $isFrontier ? 'anthropic' : '';
    $nameFallback = $isFrontier ? ljholiday_config_env('AI_MODEL', '') : '';
    $legacyInputPrice = $isFrontier ? ljholiday_legacy_price_per_million('AI_INPUT_PRICE_CENTS_PER_1K') : null;
    $legacyOutputPrice = $isFrontier ? ljholiday_legacy_price_per_million('AI_OUTPUT_PRICE_CENTS_PER_1K') : null;

    return [
        'enabled' => ljholiday_config_bool($prefix . 'ENABLED', $enabledDefault),
        'provider' => strtolower(ljholiday_config_env_or_fallback($prefix . 'PROVIDER', $providerFallback)),
        'name' => ljholiday_config_env_or_fallback($prefix . 'NAME', $nameFallback),
        'input_price_per_million' => ljholiday_price_config($prefix . 'INPUT_PRICE_PER_MILLION') ?? $legacyInputPrice ?? 0.0,
        'cached_input_price_per_million' => ljholiday_price_config($prefix . 'CACHED_INPUT_PRICE_PER_MILLION'),
        'output_price_per_million' => ljholiday_price_config($prefix . 'OUTPUT_PRICE_PER_MILLION') ?? $legacyOutputPrice ?? 0.0,
    ];
}

/**
 * Like ljholiday_config_env(), but a present, explicitly blank value (e.g. "MODEL_FRONTIER_NAME="
 * left blank in .env.example, as shipped) is treated the same as genuinely unset -- it falls
 * through to $fallback too, exactly as ljholiday_price_config() already treats a blank price.
 * Without this, a deployment whose .env happens to omit a newer key entirely (falling through
 * to the legacy AI_MODEL key correctly) and one whose .env carries that same key forward blank
 * (the common case for any .env built from .env.example) would resolve differently, for no
 * reason a deployment itself chose.
 */
function ljholiday_config_env_or_fallback(string $key, string $fallback): string
{
    $value = ljholiday_config_env($key, '');

    return $value !== '' ? $value : $fallback;
}

/**
 * A price in USD per 1,000,000 tokens. Deployment-specific, so nothing is committed: an unset
 * or non-numeric value is null, leaving the tier's own legacy fallback (frontier) or the
 * fail-closed default of 0 (cheap, in_house) to apply.
 */
function ljholiday_price_config(string $key): ?float
{
    $value = ljholiday_config_env($key, '');

    return $value !== '' && is_numeric($value) ? (float) $value : null;
}

/**
 * The legacy AI_INPUT_PRICE_CENTS_PER_1K / AI_OUTPUT_PRICE_CENTS_PER_1K keys, converted from
 * cents-per-1,000-tokens to USD-per-1,000,000-tokens (see ModelPricing::fromLegacyCentsPer1k),
 * so an existing deployment's frontier pricing keeps producing the exact same cost it always
 * has. Null (not 0) when unset, so it never overrides a genuinely configured per-million price
 * with a false "free" value.
 */
function ljholiday_legacy_price_per_million(string $legacyKey): ?float
{
    $value = ljholiday_config_env($legacyKey, '');

    return $value !== '' && is_numeric($value) ? \LjHoliday\App\Agent\ModelPricing::fromLegacyCentsPer1k((float) $value) : null;
}

function ljholiday_config_env(string $key, string $default): string
{
    $value = $_ENV[$key] ?? $_SERVER[$key] ?? $default;

    return is_string($value) ? $value : $default;
}

function ljholiday_config_bool(string $key, bool $default): bool
{
    return filter_var(ljholiday_config_env($key, $default ? 'true' : 'false'), FILTER_VALIDATE_BOOL);
}
