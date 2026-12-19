<?php

return [
    /**
     * The URL of your GitLab instance
     *
     * Use `https://gitlab.com` for GitLab.com SaaS, or the FQDN of your
     * self-managed instance (ex. `https://gitlab.example.com`).
     */
    'url' => env('GITLAB_API_URL'),

    /**
     * The access token used to authenticate with the GitLab API
     *
     * This can be a personal, group, or project access token generated on your
     * GitLab instance (ex. `glpat-...`).
     *
     * @see https://docs.gitlab.com/ee/api/rest/#authentication
     */
    'token' => env('GITLAB_API_TOKEN'),

    /**
     * The prefix that the access token must start with
     *
     * `glpat` (the default) accepts only tokens that start with `glpat-`, which
     * is the prefix of personal, group, project, and service account tokens on
     * GitLab.com and on most self-managed instances. `custom` accepts any
     * token of printable ASCII characters without whitespace, for a
     * self-managed instance whose administrator has set a custom token
     * prefix. You can also set `token_prefix` in a connection array.
     *
     * @see https://docs.gitlab.com/administration/settings/account_and_limit_settings/#personal-access-token-prefix
     */
    'token_prefix' => env('GITLAB_API_TOKEN_PREFIX', 'glpat'),

    /**
     * Whether PHP exceptions are thrown if the API experiences an error
     *
     * All requests including 4xx and 5xx errors are logged using the audit and
     * event log, including with ERROR and CRITICAL log levels. If your log
     * level in Laravel catches the problem with your bug report, then you may
     * not need these exceptions. If you want to handle problems behind the
     * scenes without users seeing an error message, then you can disable this
     * and inspect the `status` array returned in each response instead.
     *
     * @see vendor/boldlygrow/gitlab-api-client/src/Exceptions
     */
    'exceptions' => env('GITLAB_API_EXCEPTIONS', true),

    /**
     * Retries for rate limited and transient failures
     *
     * A 429 response is retried for every method after the number of seconds
     * in its `Retry-After` header, or after an exponential backoff if the
     * header is missing. A 500, 502, 503, 504, or Cloudflare 520-524 response
     * is retried with an exponential backoff for GET, PUT, and DELETE requests.
     * A POST is never retried after a 5xx response, because GitLab may have
     * processed it before the error.
     *
     * `max_attempts` is the total number of attempts including the first, so
     * `1` turns retries off. The backoff starts at `base_delay_ms` and doubles
     * with each attempt, up to `max_delay_seconds`. A `Retry-After` longer than
     * `max_delay_seconds` is not waited for: the RateLimitException is thrown
     * at once, or the response is returned when `exceptions` is false, so
     * your job can reschedule itself.
     *
     * @see https://docs.gitlab.com/security/rate_limits/
     */
    'retry' => [
        'max_attempts' => env('GITLAB_API_RETRY_MAX_ATTEMPTS', 3),
        'base_delay_ms' => env('GITLAB_API_RETRY_BASE_DELAY_MS', 1000),
        'max_delay_seconds' => env('GITLAB_API_RETRY_MAX_DELAY_SECONDS', 60),
    ],

    /**
     * Rate limit backoff before the limit is reached
     *
     * When 20% or less of the rate limit remains, a `rate-limit.approaching`
     * event is logged. Set `approaching_sleep_seconds` to sleep for that many
     * seconds after each of those requests, as versions before 5.1 did with a
     * 10 second sleep. It is `0` (off) by default, because a long running sync
     * would sleep before every request near the end of each rate limit window.
     */
    'rate_limit' => [
        'approaching_sleep_seconds' => env('GITLAB_API_RATE_LIMIT_APPROACHING_SLEEP_SECONDS', 0),
    ],

    /**
     * Request data logging configuration
     *
     * The `data` key/value pairs sent with requests are logged to improve the
     * usefulness of logs. You can disable logging of `request_data` per method
     * with the `enabled` flag, and omit sensitive keys per method with the
     * `excluded` array (ex. `content` for base64 repository file payloads).
     */
    'log' => [
        'request_data' => [
            'get' => [
                'enabled' => env('GITLAB_API_LOG_REQUEST_DATA_GET_ENABLED', true),
                'excluded' => [
                    'key',
                    'password',
                ],
            ],
            'post' => [
                'enabled' => env('GITLAB_API_LOG_REQUEST_DATA_POST_ENABLED', true),
                'excluded' => [
                    'content', // https://docs.gitlab.com/ee/api/repository_files.html
                ],
            ],
            'put' => [
                'enabled' => env('GITLAB_API_LOG_REQUEST_DATA_PUT_ENABLED', true),
                'excluded' => [
                    'content', // https://docs.gitlab.com/ee/api/repository_files.html
                ],
            ],
            'delete' => [
                'enabled' => env('GITLAB_API_LOG_REQUEST_DATA_DELETE_ENABLED', true),
                'excluded' => [],
            ],
        ],
    ],

    /**
     * The GitLab REST API version used to build request URLs
     *
     * GitLab currently uses `v4`. This is provided as a config value so the
     * version can be overridden without a package change if needed.
     */
    'version' => env('GITLAB_API_VERSION', 4),
];
