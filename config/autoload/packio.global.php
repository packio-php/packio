<?php

declare(strict_types=1);

use Packio\Organization\Application\Config\ReservedOrganizationSlugs;
use Packio\Source\Domain\ValueObject\SourceProvider;
use Sirix\Config\EnvType;

$rateLimitRetention = \env('RATE_LIMIT_RETENTION_SECONDS', null, EnvType::String);
if (null !== $rateLimitRetention) {
    $rateLimitRetention = \filter_var($rateLimitRetention, FILTER_VALIDATE_INT);
    if (false === $rateLimitRetention || $rateLimitRetention < 1) {
        throw new InvalidArgumentException('RATE_LIMIT_RETENTION_SECONDS must be a positive integer.');
    }
}

$productionMode = \env('APP_PRODUCTION', false, EnvType::Bool);
$trustedProxies = \env('TRUSTED_PROXIES', '', EnvType::String);
if ($productionMode && \in_array('*', \array_map(\trim(...), \explode(',', (string) $trustedProxies)), true)) {
    throw new RuntimeException('TRUSTED_PROXIES wildcard is not allowed in production; configure explicit proxy IPs/CIDRs.');
}

$sourceOAuthRedirectUrl = static fn (string $provider): string => \rtrim(
    (string) \env('APP_URL', 'http://packio.localhost:8080', EnvType::String),
    '/',
) . '/auth/oauth/' . $provider . '/source-callback';

return [
    'packio'          => [
        'name'            => \env('APP_NAME', \env('BRAND_PRODUCT_NAME', 'Packio', EnvType::String), EnvType::String),
        'debug'           => \env('APP_DEBUG', true, EnvType::Bool),
        'timezone'        => \env('APP_TIMEZONE', 'UTC', EnvType::String),
        'production_mode' => $productionMode,
        'release'         => [
            'file' => \env('APP_RELEASE_FILE', 'data/build/release.json', EnvType::String),
        ],
    ],

    'audit'           => [
        'retention_days' => \env('AUDIT_LOG_RETENTION_DAYS', '180', EnvType::String),
    ],

    'sign_in_history' => [
        'retention_days' => \env('SIGN_IN_HISTORY_RETENTION_DAYS', '90', EnvType::String),
    ],

    'legal'           => [
        'privacy_policy_path'   => \env('PRIVACY_POLICY_PATH', '', EnvType::String),
        'terms_of_service_path' => \env('TERMS_OF_SERVICE_PATH', '', EnvType::String),
    ],

    'branding'        => [
        'product_name'              => \env('BRAND_PRODUCT_NAME', 'Packio', EnvType::String),
        'tagline'                   => \env('BRAND_TAGLINE', 'a lightweight private package registry for Composer', EnvType::String),
        'domain'                    => \env('BRAND_DOMAIN', 'packio.localhost', EnvType::String),
        'registry_base_domain'      => \env('BRAND_REGISTRY_BASE_DOMAIN', \env('BRAND_DOMAIN', 'packio.localhost', EnvType::String), EnvType::String),
        'short_name'                => \env('BRAND_SHORT_NAME', 'packio', EnvType::String),
        'composer_repository_alias' => \env('BRAND_COMPOSER_REPOSITORY_ALIAS', 'packio', EnvType::String),
        'registry_token_prefix'     => \env('BRAND_REGISTRY_TOKEN_PREFIX', 'packio_rt_', EnvType::String),
        'registry_auth_realm'       => \env('BRAND_REGISTRY_AUTH_REALM', 'Packio', EnvType::String),
        'http_user_agent'           => \env('BRAND_HTTP_USER_AGENT', 'Packio/0.1', EnvType::String),
        'theme_storage_key'         => \env('BRAND_THEME_STORAGE_KEY', 'packio-theme', EnvType::String),
        'app_url'                   => \env('APP_URL', 'http://packio.localhost:8080', EnvType::String),
    ],

    'mail'            => [
        'dsn'  => (static function(): string {
            $dsn = \trim((string) \env('MAIL_DSN', '', EnvType::String));
            if ('' !== $dsn) {
                return $dsn;
            }
            $scheme   = \trim((string) \env('MAIL_SCHEME', 'smtp', EnvType::String));
            $host     = \trim((string) \env('MAIL_HOST', 'localhost', EnvType::String));
            $port     = (int) \env('MAIL_PORT', 1025, EnvType::Int);
            $username = \trim((string) \env('MAIL_USERNAME', '', EnvType::String));
            $password = (string) \env('MAIL_PASSWORD', '', EnvType::String);

            $authority = '' !== $username
                ? \rawurlencode($username)
                . ('' !== $password ? ':' . \rawurlencode($password) : '')
                . '@' . $host
                : $host;

            return \sprintf('%s://%s:%d', $scheme, $authority, $port);
        })(),
        'from' => (static function(): string {
            $fromAddress = \trim((string) \env('MAIL_FROM', '', EnvType::String));
            if ('' === $fromAddress) {
                $fromAddress = \trim((string) \env('MAIL_FROM_ADDRESS', 'noreply@packio.localhost', EnvType::String));
            }
            $fromName = \trim((string) \env('MAIL_FROM_NAME', '', EnvType::String));

            return '' !== $fromName
                ? \sprintf('%s <%s>', $fromName, $fromAddress)
                : $fromAddress;
        })(),
    ],

    'turnstile'       => [
        'enabled'           => \env('TURNSTILE_ENABLED', false, EnvType::Bool),
        'site_key'          => \env('TURNSTILE_SITE_KEY', '', EnvType::String),
        'secret_key'        => \env('TURNSTILE_SECRET_KEY', '', EnvType::String),
        'verify_url'        => \env('TURNSTILE_VERIFY_URL', 'https://challenges.cloudflare.com/turnstile/v0/siteverify', EnvType::String),
        'hostname'          => \env('TURNSTILE_HOSTNAME', '', EnvType::String),
        'validate_hostname' => \env('TURNSTILE_VALIDATE_HOSTNAME', true, EnvType::Bool),
    ],

    'sources'         => [
        'providers' => [
            SourceProvider::Github->value            => [
                'enabled' => \env(SourceProvider::Github->enabledEnvName(), true, EnvType::Bool),
            ],
            SourceProvider::Gitlab->value            => [
                'enabled' => \env(SourceProvider::Gitlab->enabledEnvName(), true, EnvType::Bool),
            ],
            SourceProvider::GitlabSelfHosted->value  => [
                'enabled' => \env(SourceProvider::GitlabSelfHosted->enabledEnvName(), false, EnvType::Bool),
            ],
            SourceProvider::GenericGit->value        => [
                'enabled' => \env(SourceProvider::GenericGit->enabledEnvName(), true, EnvType::Bool),
            ],
            SourceProvider::Bitbucket->value         => [
                'enabled' => \env(SourceProvider::Bitbucket->enabledEnvName(), true, EnvType::Bool),
            ],
            SourceProvider::Codeberg->value          => [
                'enabled' => \env(SourceProvider::Codeberg->enabledEnvName(), true, EnvType::Bool),
            ],
            SourceProvider::ForgejoSelfHosted->value => [
                'enabled' => \env(SourceProvider::ForgejoSelfHosted->enabledEnvName(), false, EnvType::Bool),
            ],
            SourceProvider::Gitea->value             => [
                'enabled' => \env(SourceProvider::Gitea->enabledEnvName(), true, EnvType::Bool),
            ],
            SourceProvider::GiteaSelfHosted->value   => [
                'enabled' => \env(SourceProvider::GiteaSelfHosted->enabledEnvName(), false, EnvType::Bool),
            ],
        ],
        'webhooks'  => [
            'github'    => [
                'signature_header' => \env('SOURCE_WEBHOOKS_GITHUB_SIGNATURE_HEADER', 'X-Hub-Signature-256', EnvType::String),
                'events'           => \env('SOURCE_WEBHOOKS_GITHUB_EVENTS', ['push', 'create', 'release'], EnvType::List),
            ],
            'gitlab'    => [
                'events' => \env('SOURCE_WEBHOOKS_GITLAB_EVENTS', ['Push Hook', 'Tag Push Hook'], EnvType::List),
            ],
            'bitbucket' => [
                'events' => \env('SOURCE_WEBHOOKS_BITBUCKET_EVENTS', ['repo:push'], EnvType::List),
            ],
            'codeberg'  => [
                'events' => \env('SOURCE_WEBHOOKS_CODEBERG_EVENTS', ['push', 'create', 'delete'], EnvType::List),
            ],
        ],
    ],

    'identity'        => [
        'registration_open' => \env('IDENTITY_REGISTRATION_OPEN', true, EnvType::Bool),
    ],

    'update_check'    => [
        'enabled' => \env('UPDATE_CHECK_ENABLED', true, EnvType::Bool),
    ],

    'ip_geo'          => [
        'enabled'  => \env('IP_GEO_ENABLED', false, EnvType::Bool),
        'api_key'  => \env('IP_GEO_API_KEY', '', EnvType::String),
        'base_url' => \env('IP_GEO_BASE_URL', 'https://ip-geo.info', EnvType::String),
    ],

    'organizations'   => [
        'reserved_slugs' => \env('ORGANIZATION_RESERVED_SLUGS', ReservedOrganizationSlugs::DEFAULT_SLUGS, EnvType::List),
    ],

    'oauth'           => [
        'github'    => [
            'enabled'           => \env('OAUTH_GITHUB_ENABLED', false, EnvType::Bool),
            'client_id'         => \env('OAUTH_GITHUB_CLIENT_ID', '', EnvType::String),
            'client_secret'     => \env('OAUTH_GITHUB_CLIENT_SECRET', '', EnvType::String),
            'redirect_url'      => \env('OAUTH_GITHUB_REDIRECT_URL', '', EnvType::String),
            'scopes'            => \env('OAUTH_GITHUB_SCOPES', ['read:user', 'user:email'], EnvType::List),
            'source'            => [
                'enabled'              => \env('OAUTH_GITHUB_SOURCE_ENABLED', false, EnvType::Bool),
                'client_id'            => \env('OAUTH_GITHUB_SOURCE_CLIENT_ID', '', EnvType::String),
                'client_secret'        => \env('OAUTH_GITHUB_SOURCE_CLIENT_SECRET', '', EnvType::String),
                'redirect_url'         => \env('OAUTH_GITHUB_SOURCE_REDIRECT_URL', '', EnvType::String),
                'default_redirect_url' => $sourceOAuthRedirectUrl('github'),
                'scopes'               => \env('OAUTH_GITHUB_SOURCE_SCOPES', ['read:user', 'user:email', 'repo', 'read:org'], EnvType::List),
            ],
            'authorization_url' => \env('OAUTH_GITHUB_AUTHORIZATION_URL', 'https://github.com/login/oauth/authorize', EnvType::String),
            'token_url'         => \env('OAUTH_GITHUB_TOKEN_URL', 'https://github.com/login/oauth/access_token', EnvType::String),
            'user_url'          => \env('OAUTH_GITHUB_USER_URL', 'https://api.github.com/user', EnvType::String),
        ],
        'gitlab'    => [
            'enabled'           => \env('OAUTH_GITLAB_ENABLED', false, EnvType::Bool),
            'client_id'         => \env('OAUTH_GITLAB_CLIENT_ID', '', EnvType::String),
            'client_secret'     => \env('OAUTH_GITLAB_CLIENT_SECRET', '', EnvType::String),
            'redirect_url'      => \env('OAUTH_GITLAB_REDIRECT_URL', '', EnvType::String),
            'scopes'            => \env('OAUTH_GITLAB_SCOPES', ['read_user', 'openid', 'profile'], EnvType::List),
            'source'            => [
                'enabled'              => \env('OAUTH_GITLAB_SOURCE_ENABLED', false, EnvType::Bool),
                'client_id'            => \env('OAUTH_GITLAB_SOURCE_CLIENT_ID', '', EnvType::String),
                'client_secret'        => \env('OAUTH_GITLAB_SOURCE_CLIENT_SECRET', '', EnvType::String),
                'redirect_url'         => \env('OAUTH_GITLAB_SOURCE_REDIRECT_URL', '', EnvType::String),
                'default_redirect_url' => $sourceOAuthRedirectUrl('gitlab'),
                'scopes'               => \env('OAUTH_GITLAB_SOURCE_SCOPES', ['read_user', 'api', 'read_repository'], EnvType::List),
            ],
            'authorization_url' => \env('OAUTH_GITLAB_AUTHORIZATION_URL', '', EnvType::String),
            'token_url'         => \env('OAUTH_GITLAB_TOKEN_URL', '', EnvType::String),
            'user_url'          => \env('OAUTH_GITLAB_USER_URL', '', EnvType::String),
            'base_url'          => \env('OAUTH_GITLAB_BASE_URL', 'https://gitlab.com', EnvType::String),
            'self_hosted'       => [
                'source' => [
                    'enabled' => \env('OAUTH_GITLAB_SELF_HOSTED_SOURCE_ENABLED', false, EnvType::Bool),
                ],
            ],
        ],
        'bitbucket' => [
            'enabled'           => \env('OAUTH_BITBUCKET_ENABLED', false, EnvType::Bool),
            'client_id'         => \env('OAUTH_BITBUCKET_CLIENT_ID', '', EnvType::String),
            'client_secret'     => \env('OAUTH_BITBUCKET_CLIENT_SECRET', '', EnvType::String),
            'redirect_url'      => \env('OAUTH_BITBUCKET_REDIRECT_URL', '', EnvType::String),
            'scopes'            => \env('OAUTH_BITBUCKET_SCOPES', ['account', 'email'], EnvType::List),
            'source'            => [
                'enabled'              => \env('OAUTH_BITBUCKET_SOURCE_ENABLED', false, EnvType::Bool),
                'client_id'            => \env('OAUTH_BITBUCKET_SOURCE_CLIENT_ID', '', EnvType::String),
                'client_secret'        => \env('OAUTH_BITBUCKET_SOURCE_CLIENT_SECRET', '', EnvType::String),
                'redirect_url'         => \env('OAUTH_BITBUCKET_SOURCE_REDIRECT_URL', '', EnvType::String),
                'default_redirect_url' => $sourceOAuthRedirectUrl('bitbucket'),
                'scopes'               => \env('OAUTH_BITBUCKET_SOURCE_SCOPES', ['account', 'email', 'repository', 'webhook'], EnvType::List),
            ],
            'authorization_url' => \env('OAUTH_BITBUCKET_AUTHORIZATION_URL', 'https://bitbucket.org/site/oauth2/authorize', EnvType::String),
            'token_url'         => \env('OAUTH_BITBUCKET_TOKEN_URL', 'https://bitbucket.org/site/oauth2/access_token', EnvType::String),
            'user_url'          => \env('OAUTH_BITBUCKET_USER_URL', 'https://api.bitbucket.org/2.0/user', EnvType::String),
            'emails_url'        => \env('OAUTH_BITBUCKET_EMAILS_URL', 'https://api.bitbucket.org/2.0/user/emails', EnvType::String),
        ],
        'codeberg'  => [
            'enabled'           => \env('OAUTH_CODEBERG_ENABLED', false, EnvType::Bool),
            'client_id'         => \env('OAUTH_CODEBERG_CLIENT_ID', '', EnvType::String),
            'client_secret'     => \env('OAUTH_CODEBERG_CLIENT_SECRET', '', EnvType::String),
            'redirect_url'      => \env('OAUTH_CODEBERG_REDIRECT_URL', '', EnvType::String),
            'scopes'            => \env('OAUTH_CODEBERG_SCOPES', [], EnvType::List),
            'source'            => [
                'enabled'              => \env('OAUTH_CODEBERG_SOURCE_ENABLED', false, EnvType::Bool),
                'client_id'            => \env('OAUTH_CODEBERG_SOURCE_CLIENT_ID', '', EnvType::String),
                'client_secret'        => \env('OAUTH_CODEBERG_SOURCE_CLIENT_SECRET', '', EnvType::String),
                'redirect_url'         => \env('OAUTH_CODEBERG_SOURCE_REDIRECT_URL', '', EnvType::String),
                'default_redirect_url' => $sourceOAuthRedirectUrl('codeberg'),
                'scopes'               => \env('OAUTH_CODEBERG_SOURCE_SCOPES', [], EnvType::List),
            ],
            'authorization_url' => \env('OAUTH_CODEBERG_AUTHORIZATION_URL', '', EnvType::String),
            'token_url'         => \env('OAUTH_CODEBERG_TOKEN_URL', '', EnvType::String),
            'user_url'          => \env('OAUTH_CODEBERG_USER_URL', '', EnvType::String),
            'base_url'          => \env('OAUTH_CODEBERG_BASE_URL', 'https://codeberg.org', EnvType::String),
        ],
        'forgejo'   => [
            'self_hosted' => [
                'source' => [
                    'enabled' => \env('OAUTH_FORGEJO_SELF_HOSTED_SOURCE_ENABLED', false, EnvType::Bool),
                ],
            ],
        ],
        'gitea'     => [
            'enabled'           => \env('OAUTH_GITEA_ENABLED', false, EnvType::Bool),
            'client_id'         => \env('OAUTH_GITEA_CLIENT_ID', '', EnvType::String),
            'client_secret'     => \env('OAUTH_GITEA_CLIENT_SECRET', '', EnvType::String),
            'redirect_url'      => \env('OAUTH_GITEA_REDIRECT_URL', '', EnvType::String),
            'scopes'            => \env('OAUTH_GITEA_SCOPES', [], EnvType::List),
            'source'            => [
                'enabled'              => \env('OAUTH_GITEA_SOURCE_ENABLED', false, EnvType::Bool),
                'client_id'            => \env('OAUTH_GITEA_SOURCE_CLIENT_ID', '', EnvType::String),
                'client_secret'        => \env('OAUTH_GITEA_SOURCE_CLIENT_SECRET', '', EnvType::String),
                'redirect_url'         => \env('OAUTH_GITEA_SOURCE_REDIRECT_URL', '', EnvType::String),
                'default_redirect_url' => $sourceOAuthRedirectUrl('gitea'),
                'scopes'               => \env('OAUTH_GITEA_SOURCE_SCOPES', [], EnvType::List),
            ],
            'authorization_url' => \env('OAUTH_GITEA_AUTHORIZATION_URL', '', EnvType::String),
            'token_url'         => \env('OAUTH_GITEA_TOKEN_URL', '', EnvType::String),
            'user_url'          => \env('OAUTH_GITEA_USER_URL', '', EnvType::String),
            'base_url'          => \env('OAUTH_GITEA_BASE_URL', 'https://gitea.com', EnvType::String),
            'self_hosted'       => [
                'source' => [
                    'enabled' => \env('OAUTH_GITEA_SELF_HOSTED_SOURCE_ENABLED', false, EnvType::Bool),
                ],
            ],
        ],
    ],

    'security'        => [
        'secret_encryption_key' => \env('APP_SECRET_ENCRYPTION_KEY', '', EnvType::String),

        'password_reset'        => [
            'token_ttl_seconds' => \env('PASSWORD_RESET_TOKEN_TTL_SECONDS', 3600, EnvType::Int),
        ],

        'client_ip'             => [
            'trusted_proxies' => $trustedProxies,
            'header'          => \env('TRUSTED_PROXY_CLIENT_IP_HEADER', 'X-Forwarded-For', EnvType::String),
        ],

        'rate_limits'           => [
            // Unset retention is derived after local config and route overrides.
            'retention_seconds'         => $rateLimitRetention,
            'storage_dir'               => \env('APP_RATE_LIMIT_DIR', 'data/rate-limits', EnvType::String),

            'login'                     => [
                'max_attempts'  => \env('RATE_LIMIT_LOGIN_MAX', 5, EnvType::Int),
                'decay_seconds' => \env('RATE_LIMIT_LOGIN_DECAY', 900, EnvType::Int),
            ],
            'register'                  => [
                'max_attempts'  => \env('RATE_LIMIT_REGISTER_MAX', 5, EnvType::Int),
                'decay_seconds' => \env('RATE_LIMIT_REGISTER_DECAY', 3600, EnvType::Int),
            ],
            'webhook'                   => [
                'max_attempts'  => \env('RATE_LIMIT_WEBHOOK_MAX', 60, EnvType::Int),
                'decay_seconds' => \env('RATE_LIMIT_WEBHOOK_DECAY', 60, EnvType::Int),
            ],
            'registry_auth'             => [
                'max_attempts'  => \env('RATE_LIMIT_REGISTRY_AUTH_MAX', 30, EnvType::Int),
                'decay_seconds' => \env('RATE_LIMIT_REGISTRY_AUTH_DECAY', 60, EnvType::Int),
            ],
            'api_authentication'        => [
                'max_attempts'  => \env('RATE_LIMIT_API_AUTHENTICATION_MAX', 60, EnvType::Int),
                'decay_seconds' => \env('RATE_LIMIT_API_AUTHENTICATION_DECAY', 60, EnvType::Int),
            ],
            'api_token_create'          => [
                'max_attempts'  => \env('RATE_LIMIT_API_TOKEN_CREATE_MAX', 10, EnvType::Int),
                'decay_seconds' => \env('RATE_LIMIT_API_TOKEN_CREATE_DECAY', 3600, EnvType::Int),
            ],
            'api_write'                 => [
                'max_attempts'  => \env('RATE_LIMIT_API_WRITE_MAX', 120, EnvType::Int),
                'decay_seconds' => \env('RATE_LIMIT_API_WRITE_DECAY', 60, EnvType::Int),
            ],
            'api_destructive'           => [
                'max_attempts'  => \env('RATE_LIMIT_API_DESTRUCTIVE_MAX', 30, EnvType::Int),
                'decay_seconds' => \env('RATE_LIMIT_API_DESTRUCTIVE_DECAY', 60, EnvType::Int),
            ],
            'api_queue_action'          => [
                'max_attempts'  => \env('RATE_LIMIT_API_QUEUE_ACTION_MAX', 30, EnvType::Int),
                'decay_seconds' => \env('RATE_LIMIT_API_QUEUE_ACTION_DECAY', 60, EnvType::Int),
            ],
            'api_admin_write'           => [
                'max_attempts'  => \env('RATE_LIMIT_API_ADMIN_WRITE_MAX', 60, EnvType::Int),
                'decay_seconds' => \env('RATE_LIMIT_API_ADMIN_WRITE_DECAY', 60, EnvType::Int),
            ],
            'email_verification_send'   => [
                'max_attempts'  => \env('RATE_LIMIT_EMAIL_VERIFICATION_SEND_MAX', 3, EnvType::Int),
                'decay_seconds' => \env('RATE_LIMIT_EMAIL_VERIFICATION_SEND_DECAY', 900, EnvType::Int),
            ],
            'email_verification_verify' => [
                'max_attempts'  => \env('RATE_LIMIT_EMAIL_VERIFICATION_VERIFY_MAX', 5, EnvType::Int),
                'decay_seconds' => \env('RATE_LIMIT_EMAIL_VERIFICATION_VERIFY_DECAY', 600, EnvType::Int),
            ],
            'email_verification_resend' => [
                'max_attempts'  => \env('RATE_LIMIT_EMAIL_VERIFICATION_RESEND_MAX', 3, EnvType::Int),
                'decay_seconds' => \env('RATE_LIMIT_EMAIL_VERIFICATION_RESEND_DECAY', 1800, EnvType::Int),
            ],
            'password_reset_request'    => [
                'max_attempts'  => \env('RATE_LIMIT_PASSWORD_RESET_REQUEST_MAX', 3, EnvType::Int),
                'decay_seconds' => \env('RATE_LIMIT_PASSWORD_RESET_REQUEST_DECAY', 900, EnvType::Int),
            ],
            'password_reset_submit'     => [
                'max_attempts'  => \env('RATE_LIMIT_PASSWORD_RESET_SUBMIT_MAX', 5, EnvType::Int),
                'decay_seconds' => \env('RATE_LIMIT_PASSWORD_RESET_SUBMIT_DECAY', 900, EnvType::Int),
            ],
            'password_change'           => [
                'max_attempts'  => \env('RATE_LIMIT_PASSWORD_CHANGE_MAX', 5, EnvType::Int),
                'decay_seconds' => \env('RATE_LIMIT_PASSWORD_CHANGE_DECAY', 900, EnvType::Int),
            ],
            'oauth_email'               => [
                'max_attempts'  => \env('RATE_LIMIT_OAUTH_EMAIL_MAX', 5, EnvType::Int),
                'decay_seconds' => \env('RATE_LIMIT_OAUTH_EMAIL_DECAY', 900, EnvType::Int),
            ],
        ],
    ],
];
