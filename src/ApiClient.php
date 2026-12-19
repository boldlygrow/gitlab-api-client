<?php

namespace BoldlyGrow\Gitlab;

use BoldlyGrow\AuditLog\AuditLog;
use BoldlyGrow\Gitlab\Exceptions\BadRequestException;
use BoldlyGrow\Gitlab\Exceptions\CloudflareConnectionRefusedException;
use BoldlyGrow\Gitlab\Exceptions\CloudflareConnectionUnreachableException;
use BoldlyGrow\Gitlab\Exceptions\CloudflareInternalErrorException;
use BoldlyGrow\Gitlab\Exceptions\CloudflareRequestTimeoutException;
use BoldlyGrow\Gitlab\Exceptions\CloudflareResponseTimeoutException;
use BoldlyGrow\Gitlab\Exceptions\CloudflareSslCertificateException;
use BoldlyGrow\Gitlab\Exceptions\CloudflareSslHandshakeException;
use BoldlyGrow\Gitlab\Exceptions\CloudflareUnknownErrorException;
use BoldlyGrow\Gitlab\Exceptions\ConfigurationException;
use BoldlyGrow\Gitlab\Exceptions\ConflictException;
use BoldlyGrow\Gitlab\Exceptions\ForbiddenException;
use BoldlyGrow\Gitlab\Exceptions\MethodNotAllowedException;
use BoldlyGrow\Gitlab\Exceptions\NotFoundException;
use BoldlyGrow\Gitlab\Exceptions\PreconditionFailedException;
use BoldlyGrow\Gitlab\Exceptions\RateLimitException;
use BoldlyGrow\Gitlab\Exceptions\ServerErrorException;
use BoldlyGrow\Gitlab\Exceptions\ServiceUnavailableException;
use BoldlyGrow\Gitlab\Exceptions\UnauthorizedException;
use BoldlyGrow\Gitlab\Exceptions\UnprocessableException;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * ApiResponse is the object returned by get(), post(), put(), and delete(). See parseApiResponse() for an example.
 * Static analysis in your application can use it with `@phpstan-import-type ApiResponse from ApiClient`.
 *
 * @phpstan-type ApiResponseStatus object{
 *     code: int,
 *     ok: bool,
 *     successful: bool,
 *     failed: bool,
 *     serverError: bool,
 *     clientError: bool,
 * }
 * @phpstan-type ApiResponseHeaders array<string, string|array<int, string>>
 * @phpstan-type ApiResponse object{
 *     data: mixed,
 *     headers: ApiResponseHeaders,
 *     status: ApiResponseStatus,
 * }
 * @phpstan-type ApiPaginatedResponse object{
 *     paginated_results: array<mixed>,
 *     headers: ApiResponseHeaders,
 *     status: ApiResponseStatus,
 * }
 * @phpstan-type ApiErrorResponse object{
 *     data: null,
 *     headers: array{},
 *     error: object{code: int, message: string, method: string, uri: string},
 *     status: ApiResponseStatus,
 * }
 */
class ApiClient
{
    /**
     * The 5xx status codes that are retried for idempotent requests (GET, PUT, and DELETE)
     *
     * These are the gateway and Cloudflare responses that usually mean the request did not reach GitLab or timed
     * out, and a retry is likely to succeed. A 501 (not implemented) and the Cloudflare SSL errors (525 and 526) are
     * not transient, so they are not retried.
     */
    private const RETRYABLE_SERVER_ERRORS = [500, 502, 503, 504, 520, 521, 522, 523, 524];

    /**
     * The HTTP methods that are retried after a 5xx response
     *
     * A POST is never retried after a 5xx response, because GitLab may have processed it before the error (ex. a
     * token rotation or a new member). A 429 response is retried for every method, because GitLab refused the
     * request before it was processed.
     */
    private const IDEMPOTENT_METHODS = ['get', 'put', 'delete'];

    /**
     * The application package name used in the User-Agent header, read once from `composer.json`
     */
    private static ?string $package_name = null;

    /**
     * Test the connection to the GitLab API using a simple API endpoint
     *
     * Example Usage:
     * ```php
     * use BoldlyGrow\Gitlab\ApiClient;
     * ApiClient::testConnection();
     * ```
     *
     * @link https://docs.gitlab.com/ee/api/version.html
     *
     * @param  array<string, mixed>  $connection  (optional) An array with `url` and `token`.
     *                                            If not set, the `config('gitlab-api-client')` array will be used that
     *                                            uses the GITLAB_API_* variables from your .env file.
     */
    public static function testConnection(array $connection = []): bool
    {
        $response = self::get(
            uri: 'version',
            connection: $connection
        );

        AuditLog::create(
            event_type: 'gitlab.api.test.success',
            level: 'debug',
            message: 'Success',
            method: __METHOD__,
            transaction: false
        );

        return true;
    }

    /**
     * Encode a string with GitLab URL Encoding Syntax
     *
     * When using project and file paths in URLs or query string URLs, you need
     * to use GitLab's URL encoding syntax.
     *
     * Example Usage:
     * ```
     * use BoldlyGrow\Gitlab\ApiClient;
     *
     * $response = ApiClient::get(
     *     uri: 'projects/' . ApiClient::urlencode('group_name/child_group_name/project_name')
     * );
     *
     * $response = ApiClient::get(
     *     uri: implode('', [
     *         'projects/' . $project_id . '/repository/files/',
     *         ApiClient::urlencode('app/Actions/ClassName.php'),
     *         '?ref=master'
     *     ])
     * );
     * ```
     *
     * @link https://docs.gitlab.com/ee/api/rest/index.html#namespaced-path-encoding
     * @link https://docs.gitlab.com/ee/api/rest/index.html#file-path-branches-and-tags-name-encoding
     */
    public static function urlencode(string $string): string
    {
        $string = urlencode($string);
        $string = str_replace('.', '%2E', $string);
        $string = str_replace('-', '%2D', $string);
        $string = str_replace('/', '%2F', $string);

        return $string;
    }

    /**
     * GitLab API Get Request
     *
     * Example Usage:
     * ```php
     * use BoldlyGrow\Gitlab\ApiClient;
     *
     * $response = ApiClient::get(
     *     uri: 'users/' . $id
     * );
     * ```
     *
     * @param  string                $uri         The URI with or without leading slash after `/api/v4/`
     * @param  array<mixed>          $data        (optional) Query data to apply to GET request
     * @param  array<string, mixed>  $connection  (optional) An array with `url` and `token`.
     *                                            If not set, the `config('gitlab-api-client')` array will be used that
     *                                            uses the GITLAB_API_* variables from your .env file.
     * @param  int                   $per_page    The number of results for each paginated request. The default for the API is 20. To avoid rate limits, we
     *                                            increase this to 100. This can be overridden by passing the argument in the `get()` method.
     *
     * @return ApiResponse See parseApiResponse() method. The content and schema of the data array can be found in
     *                     the API documentation for the endpoint.
     */
    public static function get(
        string $uri,
        array $data = [],
        array $connection = [],
        int $per_page = 100
    ): object {
        $connection = self::validateConnection($connection);
        $event_ms = now();

        try {
            $request = self::sendRequest(
                http_method: 'get',
                url: self::requestUrl($connection, $uri),
                connection: $connection,
                data: array_merge(['per_page' => $per_page], $data)
            );
        } catch (RequestException $exception) {
            return self::handleException(
                exception: $exception,
                method: __METHOD__,
                uri: ltrim($uri, '/')
            );
        }

        $response = self::parseApiResponse($request);
        $query_string = $data ? '?' . http_build_query($data) : '';
        self::logResponse(
            event_ms: $event_ms,
            method: __METHOD__,
            url: self::requestUrl($connection, $uri) . $query_string,
            request_data: $data,
            response: $response
        );
        self::throwExceptionIfEnabled(
            method: 'get',
            url: self::requestUrl($connection, $uri) . $query_string,
            response: $response
        );

        // The X-Next-Page header says that there is another page, and the Link header has its URL. A response
        // without a next link is returned as a single page instead of failing.
        $paginated_url = self::checkForPagination($response->headers)
            ? self::generateNextPaginatedResultUrl($response->headers)
            : null;

        if ($paginated_url !== null) {
            AuditLog::create(
                event_type: 'gitlab.api.get.process.pagination.started',
                level: 'debug',
                message: 'Paginated Results Process Started',
                metadata: [
                    'uri' => ltrim($uri, '/'),
                ],
                method: __METHOD__,
                transaction: false
            );

            $paginated_results = self::getPaginatedResults(
                connection: $connection,
                paginated_url: $paginated_url,
                data: $response->data
            );

            // Parse API Response and convert to returnable object with expected format
            $response = self::parseApiResponse((object) [
                'paginated_results' => $paginated_results,
                'headers' => $response->headers,
                'status' => $response->status,
            ]);

            // The records are counted before parseApiResponse() casts them to an object, which is not countable
            $count_records = count($paginated_results);
            $duration_ms_per_record = $count_records ? (int) ($event_ms->diffInMilliseconds() / $count_records) : null;

            AuditLog::create(
                count_records: $count_records,
                duration_ms: $event_ms,
                duration_ms_per_record: $duration_ms_per_record,
                event_type: 'gitlab.api.get.process.pagination.finished',
                level: 'debug',
                message: 'Paginated Results Process Complete',
                metadata: [
                    'uri' => ltrim($uri, '/'),
                ],
                method: __METHOD__,
                transaction: false
            );
        }

        return $response;
    }

    /**
     * GitLab API POST Request
     *
     * This method is called from other services to perform a POST request and return a structured object.
     *
     * Example Usage:
     * ```php
     * use BoldlyGrow\Gitlab\ApiClient;
     *
     * $response = ApiClient::post(
     *     uri: 'projects',
     *     data: [
     *         'name' => 'My Cool Project',
     *         'path' => 'my-cool-project'
     *     ]
     * );
     * ```
     *
     * @param  string                $uri         The URI with or without leading slash after `/api/v4/`
     * @param  array<mixed>          $data        (optional) Post Body array
     * @param  array<string, mixed>  $connection  (optional) An array with `url` and `token`.
     *                                            If not set, the `config('gitlab-api-client')` array will be used that
     *                                            uses the GITLAB_API_* variables from your .env file.
     *
     * @return ApiResponse See parseApiResponse() method. The content and schema of the data array can be found in
     *                     the API documentation for the endpoint.
     */
    public static function post(
        string $uri,
        array $data = [],
        array $connection = []
    ): object {
        $connection = self::validateConnection($connection);
        $event_ms = now();

        try {
            $request = self::sendRequest(
                http_method: 'post',
                url: self::requestUrl($connection, $uri),
                connection: $connection,
                data: $data
            );
        } catch (RequestException $exception) {
            return self::handleException(
                exception: $exception,
                method: __METHOD__,
                uri: ltrim($uri, '/')
            );
        }

        $response = self::parseApiResponse($request);
        self::logResponse(
            event_ms: $event_ms,
            method: __METHOD__,
            url: self::requestUrl($connection, $uri),
            request_data: $data,
            response: $response
        );
        self::throwExceptionIfEnabled(
            method: 'post',
            url: self::requestUrl($connection, $uri),
            response: $response
        );

        return $response;
    }

    /**
     * GitLab API PUT Request
     *
     * This method is called from other services to perform a PUT request and
     * return a structured object.
     *
     * Example Usage:
     * ```php
     * use BoldlyGrow\Gitlab\ApiClient;
     *
     * $project_id = '12345678';
     * $response = ApiClient::put(
     *     uri: 'projects/' . $project_id,
     *     data: [
     *         'description' => 'This is an updated project description'
     *     ]
     * );
     * ```
     *
     * @param  string                $uri         The URI with or without leading slash after `/api/v4/`
     * @param  array<mixed>          $data        (optional) Request data to send with PUT request
     * @param  array<string, mixed>  $connection  (optional) An array with `url` and `token`.
     *                                            If not set, the `config('gitlab-api-client')` array will be used that
     *                                            uses the GITLAB_API_* variables from your .env file.
     *
     * @return ApiResponse See parseApiResponse() method. The content and schema of the data array can be found in
     *                     the API documentation for the endpoint.
     */
    public static function put(
        string $uri,
        array $data = [],
        array $connection = []
    ): object {
        $connection = self::validateConnection($connection);
        $event_ms = now();

        try {
            $request = self::sendRequest(
                http_method: 'put',
                url: self::requestUrl($connection, $uri),
                connection: $connection,
                data: $data
            );
        } catch (RequestException $exception) {
            return self::handleException(
                exception: $exception,
                method: __METHOD__,
                uri: ltrim($uri, '/')
            );
        }

        $response = self::parseApiResponse($request);

        self::logResponse(
            event_ms: $event_ms,
            method: __METHOD__,
            url: self::requestUrl($connection, $uri),
            request_data: $data,
            response: $response
        );

        self::throwExceptionIfEnabled(
            method: 'put',
            url: self::requestUrl($connection, $uri),
            response: $response
        );

        return $response;
    }

    /**
     * GitLab API DELETE Request
     *
     * This method is called from other services to perform a DELETE request and return a structured object.
     *
     * Example Usage:
     * ```php
     * use BoldlyGrow\Gitlab\ApiClient;
     *
     * $user_id = '12345678';
     * $response = ApiClient::delete('users/' . $user_id);
     * ```
     *
     * @param  string                $uri         The URI with or without leading slash after `/api/v4/`
     * @param  array<mixed>          $data        (optional) Request data to send with DELETE request
     * @param  array<string, mixed>  $connection  (optional) An array with `url` and `token`.
     *                                            If not set, the `config('gitlab-api-client')` array will be used that
     *                                            uses the GITLAB_API_* variables from your .env file.
     *
     * @return ApiResponse See parseApiResponse() method. The content and schema of the data array can be found in
     *                     the API documentation for the endpoint.
     */
    public static function delete(string $uri, array $data = [], array $connection = []): object
    {
        $connection = self::validateConnection($connection);
        $event_ms = now();

        try {
            $request = self::sendRequest(
                http_method: 'delete',
                url: self::requestUrl($connection, $uri),
                connection: $connection,
                data: $data
            );
        } catch (RequestException $exception) {
            return self::handleException(
                exception: $exception,
                method: __METHOD__,
                uri: ltrim($uri, '/')
            );
        }

        $response = self::parseApiResponse($request);
        self::logResponse(
            event_ms: $event_ms,
            method: __METHOD__,
            url: self::requestUrl($connection, $uri),
            request_data: $data,
            response: $response
        );
        self::throwExceptionIfEnabled(
            method: 'delete',
            url: self::requestUrl($connection, $uri),
            response: $response
        );

        return $response;
    }

    /**
     * Validate connection config array
     *
     * A token must start with `glpat-` unless the connection sets `token_prefix` to `custom`, which accepts any
     * token of printable ASCII characters without whitespace. GitLab self-managed instances can set their own token prefix, so a token
     * from such an instance does not start with `glpat-`.
     *
     * @link https://docs.gitlab.com/administration/settings/account_and_limit_settings/#personal-access-token-prefix
     *
     * @param  array<string, mixed>  $connection  An array with `url`, `token`, and optionally `token_prefix`.
     *
     * @return array<string, mixed>
     */
    private static function validateConnection(array $connection): array
    {
        if (empty($connection)) {
            $connection = config('gitlab-api-client');
        }

        $token_prefix = $connection['token_prefix'] ?? 'glpat';

        $validator = Validator::make($connection, [
            'url' => 'required|url:https',
            'token_prefix' => 'sometimes|in:glpat,custom',
            'token' => $token_prefix === 'custom'
                // Any printable ASCII token without whitespace, so a token can't inject a header
                ? ['required', 'string', 'regex:/^[\x21-\x7E]+$/']
                // Matches legacy glpat-XXXX (20 chars) OR modern glpat-XXXX.XX.XXXXX formats
                : ['required', 'regex:/^glpat-[A-Za-z0-9_-]{20,40}(\.[a-z0-9]{2}\.[a-z0-9]{5,15})?$/'],
        ]);

        if ($validator->fails()) {
            AuditLog::create(
                errors: $validator->errors()->all(),
                event_type: 'gitlab.api.validate.error',
                level: 'critical',
                message: 'Error',
                method: __METHOD__,
                transaction: true
            );
            throw new ConfigurationException(implode(' ', [
                'Gitlab API configuration validation error.',
                'This occurred in ' . __METHOD__ . '.',
                '(Solution) ' . implode(' ', $validator->errors()->all()),
            ]));
        }

        return $validator->validated();
    }

    /**
     * Build the full API URL for a URI
     *
     * The URI can have a leading slash and the connection URL can have a trailing slash, so both are trimmed to avoid
     * a double slash that the API routes to a different endpoint.
     *
     * @param  array<string, mixed>  $connection  An array with `url` and `token`.
     * @param  string                $uri         The URI with or without leading slash after `/api/v4/`
     *
     * @return string Ex. `https://gitlab.com/api/v4/projects/123`
     */
    private static function requestUrl(array $connection, string $uri): string
    {
        return implode('/', [
            rtrim($connection['url'], '/'),
            'api/v' . config('gitlab-api-client.version'),
            ltrim($uri, '/'),
        ]);
    }

    /**
     * Set the request headers for the GitLab API request
     *
     * @param  array<string, mixed>  $connection  An array with `url` and `token`.
     *
     * @return array<string, string>
     */
    private static function getRequestHeaders(array $connection): array
    {
        return [
            'Authorization' => 'Bearer ' . $connection['token'],
            'User-Agent' => implode(' ', [
                self::packageName(),
                'boldlygrow/gitlab-api-client',
                'Laravel/' . app()->version(),
                'PHP/' . phpversion(),
            ]),
        ];
    }

    /**
     * Get the name of the application package for the User-Agent header
     *
     * The name is read from the application's `composer.json` on the first request and kept for the rest of the
     * process, so a sync that sends thousands of requests reads the file once. An application without a readable
     * `composer.json` uses the `app.name` config value instead.
     *
     * @return string Ex. `Acme/Provisioning-App`
     */
    private static function packageName(): string
    {
        if (self::$package_name === null) {
            $path = base_path('composer.json');
            $composer_array = is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;
            $name = is_array($composer_array) && is_string($composer_array['name'] ?? null)
                ? $composer_array['name']
                : (string) config('app.name', 'Laravel');

            self::$package_name = Str::title($name);
        }

        return self::$package_name;
    }

    /**
     * Send a request to the GitLab API, retrying a rate limited or transient failure
     *
     * A 429 response is retried for every method after the number of seconds in its `Retry-After` header, or after
     * an exponential backoff when the header is missing. A 5xx response that is usually transient (see
     * RETRYABLE_SERVER_ERRORS) is retried with an exponential backoff for GET, PUT, and DELETE requests only. A POST
     * is never retried after a 5xx response, because GitLab may have processed it before the error.
     *
     * The number of attempts and the delays are set in the `retry` config. A `Retry-After` longer than
     * `retry.max_delay_seconds` is not waited for, so the response is returned and the caller receives the
     * RateLimitException instead of a request that blocks for minutes. A connection failure (ex. a timeout) is never
     * retried, because the request may have been processed.
     *
     * @param  string                $http_method  The lowercase HTTP method (ex. `get`)
     * @param  string                $url          The full URL including the base URL and URI
     * @param  array<string, mixed>  $connection   An array with `url` and `token`.
     * @param  array<mixed>          $data         The query string data (GET) or request body (POST, PUT, DELETE)
     */
    private static function sendRequest(
        string $http_method,
        string $url,
        array $connection,
        array $data = []
    ): Response {
        $attempt = 1;

        while (true) {
            $pending_request = Http::withHeaders(self::getRequestHeaders($connection));

            $request = match ($http_method) {
                'get' => $data ? $pending_request->get(url: $url, query: $data) : $pending_request->get(url: $url),
                'post' => $pending_request->post(url: $url, data: $data),
                'put' => $pending_request->put(url: $url, data: $data),
                default => $pending_request->delete(url: $url, data: $data),
            };

            $delay_ms = self::retryDelay($http_method, $request, $attempt);

            if ($delay_ms === null) {
                return $request;
            }

            AuditLog::create(
                event_type: 'gitlab.api.' . $http_method . '.retrying',
                level: 'warning',
                message: 'Retrying Request',
                metadata: [
                    'attempt' => $attempt,
                    'delay_ms' => $delay_ms,
                    'status_code' => $request->status(),
                    'url' => $url,
                ],
                method: __METHOD__,
                transaction: false
            );

            Sleep::for($delay_ms)->milliseconds();

            $attempt++;
        }
    }

    /**
     * Get the number of milliseconds to wait before retrying a request, or null if it is not retried
     *
     * @param  string    $http_method  The lowercase HTTP method (ex. `get`)
     * @param  Response  $request      The response to the attempt that was just sent
     * @param  int       $attempt      The number of the attempt that was just sent, starting at 1
     */
    private static function retryDelay(string $http_method, Response $request, int $attempt): ?int
    {
        $max_attempts = max(1, (int) config('gitlab-api-client.retry.max_attempts', 3));

        if ($attempt >= $max_attempts) {
            return null;
        }

        $status = $request->status();
        $rate_limited = $status === 429;
        $transient = in_array($status, self::RETRYABLE_SERVER_ERRORS, true)
            && in_array($http_method, self::IDEMPOTENT_METHODS, true);

        if (! $rate_limited && ! $transient) {
            return null;
        }

        $max_delay_ms = max(0, (int) config('gitlab-api-client.retry.max_delay_seconds', 60)) * 1000;

        if ($rate_limited && ($retry_after_ms = self::retryAfterMilliseconds($request)) !== null) {
            return $retry_after_ms <= $max_delay_ms ? $retry_after_ms : null;
        }

        $base_delay_ms = max(0, (int) config('gitlab-api-client.retry.base_delay_ms', 1000));

        return (int) min($base_delay_ms * (2 ** ($attempt - 1)), $max_delay_ms);
    }

    /**
     * Read the `Retry-After` header of a response in milliseconds
     *
     * The header is either a number of seconds or an HTTP date (RFC 9110 10.2.3). GitLab sends seconds.
     *
     * @link https://docs.gitlab.com/security/rate_limits/#rate-limiting-responses
     *
     * @param  Response  $request  The response to read the header from
     */
    private static function retryAfterMilliseconds(Response $request): ?int
    {
        $retry_after = trim($request->header('Retry-After'));

        if ($retry_after === '') {
            return null;
        }

        if (ctype_digit($retry_after)) {
            return (int) $retry_after * 1000;
        }

        $timestamp = strtotime($retry_after);

        return $timestamp === false ? null : max(0, $timestamp - time()) * 1000;
    }

    /**
     * Convert API Response Headers to Array
     *
     * This method is called from the parseApiResponse method to prettify the Guzzle Headers that are an array with
     * nested array for each value, and converts the single array values into strings and converts to an object for
     * easier and consistent accessibility with the parseApiResponse format.
     *
     * @param  array<string, string|array<int, string>>  $header_response
     *                                                                     [
     *                                                                     "Date" => [
     *                                                                     "Tue, 02 Nov 2021 16:00:30 GMT",
     *                                                                     ],
     *                                                                     "Content-Type" => [
     *                                                                     "application/json",
     *                                                                     ],
     *                                                                     "Transfer-Encoding" => [
     *                                                                     "chunked",
     *                                                                     ],
     *                                                                     "Connection" => [
     *                                                                     "keep-alive",
     *                                                                     ],
     *                                                                     "Cache-Control" => [
     *                                                                     "max-age=0, private, must-revalidate",
     *                                                                     ],
     *                                                                     "Etag" => [
     *                                                                     "W/"ef80161dad0045459a87879e4d6b0769"",
     *                                                                     ],
     *                                                                     ...(truncated)
     *                                                                     ]
     *
     * @return ApiResponseHeaders
     *                            {
     *                            "Date" => "Tue, 02 Nov 2021 16:28:37 GMT",
     *                            "Content-Type" => "application/json",
     *                            "Transfer-Encoding" => "chunked",
     *                            "Connection" => "keep-alive",
     *                            "Cache-Control" => "max-age=0, private, must-revalidate",
     *                            "Etag" => "W/"534830b145cda36bcd6bcd91c3ed3742"",
     *                            "Link": (truncated),
     *                            "Vary" => "Origin",
     *                            "X-Content-Type-Options" => "nosniff",
     *                            "X-Frame-Options" => "SAMEORIGIN",
     *                            "X-Next-Page" => "",
     *                            "X-Page" => "1",
     *                            "X-Per-Page" => "20",
     *                            "X-Prev-Page" => "",
     *                            "X-Request-Id" => "01FKGQPA4V7TPC70J60J72GJ30",
     *                            "X-Runtime" => "0.148641",
     *                            "X-Total" => "1",
     *                            "X-Total-Pages" => "1",
     *                            "RateLimit-Observed" => "2",
     *                            "RateLimit-Remaining" => "1998",
     *                            "RateLimit-Reset" => "1635870577",
     *                            "RateLimit-ResetTime" => "Tue, 02 Nov 2021 16:29:37 GMT",
     *                            "RateLimit-Limit" => "2000",
     *                            "GitLab-LB" => "fe-14-lb-gprd",
     *                            "GitLab-SV" => "localhost",
     *                            "CF-Cache-Status" => "DYNAMIC",
     *                            "Expect-CT" => "max-age=604800, report-uri="https://report-uri.cloudflare.com/cdn-cgi/beacon/expect-ct"",
     *                            "Strict-Transport-Security" => "max-age=31536000",
     *                            "Server" => "cloudflare",
     *                            "CF-RAY" => "6a7ebcad3ce908db-SEA",
     *                            }
     */
    private static function convertHeadersToArray(array $header_response): array
    {
        $headers = [];

        foreach ($header_response as $header_key => $header_value) {
            if (is_array($header_value)) {
                // If array has multiple keys, leave as array
                if (count($header_value) > 1) {
                    $headers[$header_key] = $header_value;
                } else {
                    $headers[$header_key] = $header_value[0];
                }
            } else {
                $headers[$header_key] = $header_value;
            }
        }

        return $headers;
    }

    /**
     * Check if the responses uses pagination and contains multiple pages
     *
     * @see https://docs.gitlab.com/ee/api/rest/index.html#other-pagination-headers
     *
     * @param  ApiResponseHeaders  $headers  API response headers from API request or parsed response.
     *
     * @return bool
     *              True if the response requires multiple pages
     *              False if response is a single page
     */
    private static function checkForPagination(array $headers): bool
    {
        if (array_key_exists('x-next-page', $headers) && $headers['x-next-page'] != '') {
            return true;
        } elseif (array_key_exists('X-Next-Page', $headers) && $headers['X-Next-Page'] != '') {
            return true;
        } else {
            return false;
        }
    }

    /**
     * Parse the header array for the paginated URL that contains `next`.
     *
     * @see https://docs.gitlab.com/ee/api/rest/index.html#pagination-link-header
     *
     * @param  ApiResponseHeaders  $headers  API response headers from GitLab request or parsed response.
     *
     * @return ?string
     *                 https://gitlab.com/api/v4/projects/123456/issues/236/notes?page=3&per_page=100
     */
    private static function generateNextPaginatedResultUrl(
        array $headers,
    ): ?string {
        // GitLab sends one Link header with comma-separated links, but a response with more than one Link header is
        // kept as an array by convertHeadersToArray(), so each value is split.
        $links = [];
        foreach ((array) ($headers['Link'] ?? $headers['link'] ?? []) as $link_header) {
            $links = array_merge($links, explode(', ', $link_header));
        }

        foreach ($links as $link_url) {
            if (Str::contains($link_url, 'next')) {
                // Remove the '<' and '>; rel="next"' that is around the next api_url
                // Before: <https://gitlab.com/api/v4/projects/123456/issues/236/notes?page=3&per_page=100>; rel="next"
                // After: https://gitlab.com/api/v4/projects/123456/issues/236/notes?page=3&per_page=100
                $url_query = Str::remove('<', $link_url);
                $url_query = Str::remove('>; rel="next"', $url_query);

                return $url_query;
            }
        }

        return null;
    }

    /**
     * Helper function used to get GitLab API results that require pagination.
     *
     * @link https://docs.gitlab.com/ee/api/rest/#pagination
     *
     * @param  array<string, mixed>  $connection     An array with `url` and `token`.
     * @param  string                $paginated_url  The paginated URL generated in the get() method
     * @param  array<mixed>          $data           An array of records from the first page to append to paginated results
     *
     * @return array<mixed>
     *                      An array of the response objects for each page combined.
     */
    private static function getPaginatedResults(
        array $connection,
        string $paginated_url,
        array $data = []
    ): array {
        do {
            $event_ms = now();

            $request = self::sendRequest(
                http_method: 'get',
                url: $paginated_url,
                connection: $connection
            );

            $response = self::parseApiResponse($request);
            self::logResponse(
                event_ms: $event_ms,
                method: __METHOD__,
                url: $paginated_url,
                response: $response
            );
            self::throwExceptionIfEnabled(
                method: 'get|paginated',
                url: $paginated_url,
                response: $response
            );

            $data[] = $response->data;

            if (self::checkForPagination($response->headers)) {
                $paginated_url = self::generateNextPaginatedResultUrl($response->headers);
            } else {
                $paginated_url = null;
            }
        } while ($paginated_url != null);

        return collect($data)->flatten(1)->toArray();
    }

    /**
     * Parse the API response and return custom formatted response for consistency
     *
     * @link https://laravel.com/docs/10.x/http-client#making-requests
     *
     * @param  Response|ApiPaginatedResponse  $response  Response object from API results, or the combined pages
     *                                                   from getPaginatedResults()
     *
     * @return ApiResponse Custom response returned for consistency
     *                     {
     *                     +"data": {
     *                     +"id": 12345678
     *                     +"name": "Dade Murphy"
     *                     +"username": "z3r0c00l"
     *                     +"state": "active"
     *                     }
     *                     +"headers": {
     *                     +"Date": "Fri, 12 Nov 2021 20:13:55 GMT"
     *                     +"Content-Type": "application/json"
     *                     +"Content-Length": "1623"
     *                     +"Connection": "keep-alive"
     *                     }
     *                     +"status": {
     *                     +"code": 200
     *                     +"ok": true
     *                     +"successful": true
     *                     +"failed": false
     *                     +"serverError": false
     *                     +"clientError": false
     *                     }
     *                     }
     */
    private static function parseApiResponse(object $response): object
    {
        if (! $response instanceof Response) {
            return (object) [
                'data' => (object) $response->paginated_results,
                'headers' => self::convertHeadersToArray($response->headers),
                'status' => $response->status,
            ];
        } else {
            return (object) [
                'data' => $response->object(),
                'headers' => self::convertHeadersToArray($response->headers()),
                'status' => (object) [
                    'code' => $response->status(),
                    'ok' => $response->ok(),
                    'successful' => $response->successful(),
                    'failed' => $response->failed(),
                    'serverError' => $response->serverError(),
                    'clientError' => $response->clientError(),
                ],
            ];
        }
    }

    /**
     * Parse the reason for an unsuccessful API response into a human readable string
     *
     * The GitLab API does not use a consistent key for error messages, so the reason for a failed
     * request is discarded when only checking a single key.
     *
     * - `error` is used when Grape rejects the request before it reaches the application, usually
     *   for a missing or invalid query string or request body parameter.
     *   Ex. `{"error":"ref is missing"}`
     * - `message` is used when the application or a model validator rejects the request. This is
     *   either a string or an object keyed by attribute name with an array of messages.
     *   Ex. `{"message":"400 Bad request - Duplicate branch name"}`
     *   Ex. `{"message":{"name":["has already been taken"]}}`
     * - `error_description` is used by the OAuth endpoints.
     *   Ex. `{"error":"invalid_grant","error_description":"The provided authorization grant is invalid"}`
     *
     * @param  ApiResponse  $response  The HTTP response formatted with $this->parseApiResponse()
     *
     * @return ?string The reason for the error or null if the response body is empty
     *                 Ex. `ref is missing`
     *                 Ex. `name: has already been taken, path: can't be blank`
     */
    private static function parseErrorMessage(object $response): ?string
    {
        $data = $response->data ?? null;

        // An empty body (ex. a 204 No Content or a non-JSON body that could not be decoded) has no reason
        if (blank($data) || ((is_object($data) || is_array($data)) && blank((array) $data))) {
            return null;
        }

        foreach (['error_description', 'error', 'message'] as $key) {
            $value = data_get($data, $key);

            if (! blank($value)) {
                return self::flattenErrorMessage($value);
            }
        }

        // The response body does not use a known error key (ex. an HTML error page from a proxy or
        // an undocumented response), so the entire body is returned to avoid discarding the reason.
        return Str::limit(is_scalar($data) ? (string) $data : (string) json_encode($data), 1000);
    }

    /**
     * Flatten a nested error message into a single line string
     *
     * @param  mixed  $value  A string, array, or object from an error response body
     *
     * @return string Ex. `name: has already been taken, path: can't be blank`
     */
    private static function flattenErrorMessage(mixed $value): string
    {
        if (is_scalar($value)) {
            return trim((string) $value);
        }

        $messages = [];

        foreach ((array) $value as $key => $item) {
            $item = self::flattenErrorMessage($item);

            $messages[] = is_string($key) ? $key . ': ' . $item : $item;
        }

        return implode(', ', $messages);
    }

    /**
     * Handle GitLab API Exception
     *
     * @param  RequestException  $exception  An instance of the exception
     * @param  string            $method     The upstream method that invoked this method for traceability
     *                                       Ex. __METHOD__
     * @param  string            $uri        HTTP Request URI
     *
     * @return ApiErrorResponse
     *                          {
     *                          +"data": null
     *                          +"headers": []
     *                          +"error": {
     *                          +"code": "<string>"
     *                          +"message": "<string>"
     *                          +"method": "<string>"
     *                          +"uri": "<string>"
     *                          }
     *                          +"status": {
     *                          +"code": 400
     *                          +"ok": false
     *                          +"successful": false
     *                          +"failed": true
     *                          +"serverError": false
     *                          +"clientError": true
     *                          }
     */
    private static function handleException(
        RequestException $exception,
        string $method,
        string $uri
    ): object {
        AuditLog::create(
            errors: [
                'code' => $exception->getCode(),
                'message' => $exception->getMessage(),
                'trace' => self::traceWithoutArguments($exception),
            ],
            event_type: 'gitlab.api.' . explode('::', $method)[1] . '.error.http.exception',
            level: 'error',
            message: 'HTTP Response Exception',
            metadata: [
                'uri' => ltrim($uri, '/'),
            ],
            method: $method,
            transaction: true
        );

        // The empty data and headers keep the same properties as a response from parseApiResponse(), since this is
        // returned by the same methods.
        return (object) [
            'data' => null,
            'headers' => [],
            'error' => (object) [
                'code' => $exception->getCode(),
                'message' => $exception->getMessage(),
                'method' => $method,
                'uri' => ltrim($uri, '/'),
            ],
            'status' => (object) [
                'code' => $exception->getCode(),
                'ok' => false,
                'successful' => false,
                'failed' => true,
                'serverError' => true,
                'clientError' => false,
            ],
        ];
    }

    /**
     * Create a log entry for an API call
     *
     * This method is called from other methods and create log entry and throw exception
     *
     * @param  string            $method        The upstream method that invoked this method for traceability
     *                                          Ex. __METHOD__
     * @param  string            $url           The URL of the API call including the concatenated base URL and URI
     * @param  ApiResponse       $response      The HTTP response formatted with $this->parseApiResponse()
     * @param  array<mixed>      $request_data  (optional) The request data, which is logged without the keys that are
     *                                          excluded in the `log.request_data` config for the method
     * @param  ?CarbonInterface  $event_ms      A process start timestamp used to calculate duration in ms for logs
     */
    private static function logResponse(
        string $method,
        string $url,
        object $response,
        array $request_data = [],
        ?CarbonInterface $event_ms = null
    ): void {
        $log_types = [
            200 => ['event_type' => 'success', 'level' => 'debug'],
            201 => ['event_type' => 'success', 'level' => 'debug'],
            202 => ['event_type' => 'success', 'level' => 'debug'],
            204 => ['event_type' => 'success', 'level' => 'debug'],
            400 => ['event_type' => 'warning.bad-request', 'level' => 'warning'],
            401 => ['event_type' => 'error.unauthorized', 'level' => 'error'],
            403 => ['event_type' => 'error.forbidden', 'level' => 'error'],
            404 => ['event_type' => 'warning.not-found', 'level' => 'warning'],
            405 => ['event_type' => 'error.method-not-allowed', 'level' => 'error'],
            409 => ['event_type' => 'error.conflict', 'level' => 'error'],
            412 => ['event_type' => 'error.precondition-failed', 'level' => 'error'],
            422 => ['event_type' => 'error.unprocessable', 'level' => 'error'],
            429 => ['event_type' => 'critical.rate-limit', 'level' => 'critical'],
            500 => ['event_type' => 'critical.server-error', 'level' => 'critical'],
            501 => ['event_type' => 'error.not-implemented', 'level' => 'error'],
            503 => ['event_type' => 'critical.server-unavailable', 'level' => 'critical'],
            520 => ['event_type' => 'critical.cloudflare.unknown.retryable', 'level' => 'warning'],
            521 => ['event_type' => 'critical.cloudflare.connection-refused', 'level' => 'critical'],
            522 => ['event_type' => 'critical.cloudflare.request-timeout', 'level' => 'critical'],
            523 => ['event_type' => 'critical.cloudflare.connection-unreachable', 'level' => 'critical'],
            524 => ['event_type' => 'critical.cloudflare.response-timeout', 'level' => 'critical'],
            525 => ['event_type' => 'critical.cloudflare.ssl-handshake', 'level' => 'critical'],
            526 => ['event_type' => 'critical.cloudflare.ssl-certificate', 'level' => 'critical'],
            530 => ['event_type' => 'critical.cloudflare.internal-error', 'level' => 'critical'],
        ];

        // A status code that is not listed above (ex. a 502 or 504 from a gateway) is logged with the event type for
        // its range instead of failing with an undefined array key before throwExceptionIfEnabled() is reached.
        $log_type = $log_types[$response->status->code] ?? match (true) {
            $response->status->successful => ['event_type' => 'success', 'level' => 'debug'],
            $response->status->clientError => ['event_type' => 'error.client-error', 'level' => 'error'],
            $response->status->serverError => ['event_type' => 'critical.server-error', 'level' => 'critical'],
            default => ['event_type' => 'warning.unexpected-status', 'level' => 'warning'],
        };

        $errors = [];
        if ($response->status->failed && ($error_message = self::parseErrorMessage($response)) !== null) {
            $errors['message'] = $error_message;
        }

        $message = 'Success';
        if ($response->status->clientError) {
            $message = 'Client Error';
        }
        if ($response->status->serverError) {
            $message = 'Server Error';
        }

        $count_records = null;
        if ($response->status->ok && is_countable($response->data)) {
            $count_records = count($response->data);
        }

        $event_ms_per_record = null;
        if ($event_ms && $count_records && $count_records > 1) {
            $event_ms_per_record = (int) ($event_ms->diffInMilliseconds() / $count_records);
        }

        $metadata = [];
        $metadata['url'] = $url;

        $rate_limit_remaining = null;
        if (isset($response->headers['RateLimit-Remaining'])) {
            $rate_limit_remaining = $response->headers['RateLimit-Remaining'];
            $metadata['rate_limit_remaining'] = $rate_limit_remaining;
        } elseif (isset($response->headers['ratelimit-remaining'])) {
            $rate_limit_remaining = $response->headers['ratelimit-remaining'];
            $metadata['rate_limit_remaining'] = $rate_limit_remaining;
        }

        $method_suffix = explode('::', $method)[1];

        if (! empty($request_data)) {
            unset($request_data['key']);
            unset($request_data['password']);

            // If the method is in config/gitlab-api-client.php, check if request_data is enabled and whether any keys
            // should be excluded from being logged (usually for sanitization or length reasons)
            if (in_array($method_suffix, array_keys(config('gitlab-api-client.log.request_data')))) {
                if (config('gitlab-api-client.log.request_data.' . $method_suffix . '.enabled')) {
                    $metadata['request_data'] = collect($request_data)->except(
                        config('gitlab-api-client.log.request_data.' . $method_suffix . '.excluded')
                    )->toArray();
                }
            } else {
                $metadata['request_data'] = $request_data;
            }
        }

        AuditLog::create(
            count_records: $count_records,
            errors: $errors,
            event_ms: $event_ms,
            event_ms_per_record: $event_ms_per_record,
            event_type: implode('.', [
                'gitlab',
                'api',
                $method_suffix,
                $log_type['event_type'],
            ]),
            level: $log_type['level'],
            message: $message,
            metadata: $metadata,
            method: $method,
            transaction: false
        );

        if ($rate_limit_remaining) {
            self::checkIfRateLimitApproaching($method, $url, $response);
            self::checkIfRateLimitExceeded($method, $url, $response);
        }
    }

    /**
     * Throw an exception for a 4xx or 5xx response for an API call
     *
     * This method checks whether the .env variable or config value for `GITLAB_API_EXCEPTIONS=true`
     *
     * @param  string       $method    The lowercase name of the method that calls this function (ex. `get`)
     * @param  string       $url       The URL of the API call including the concatenated base URL and URI
     * @param  ApiResponse  $response  The HTTP response formatted with $this->parseApiResponse()
     *
     * @throws BadRequestException
     * @throws CloudflareConnectionRefusedException
     * @throws CloudflareConnectionUnreachableException
     * @throws CloudflareRequestTimeoutException
     * @throws CloudflareResponseTimeoutException
     * @throws CloudflareSslCertificateException
     * @throws CloudflareSslHandshakeException
     * @throws CloudflareUnknownErrorException
     * @throws ConflictException
     * @throws ForbiddenException
     * @throws MethodNotAllowedException
     * @throws NotFoundException
     * @throws PreconditionFailedException
     * @throws RateLimitException
     * @throws ServerErrorException
     * @throws UnauthorizedException
     * @throws UnprocessableException
     */
    private static function throwExceptionIfEnabled(
        string $method,
        string $url,
        object $response
    ): void {
        if (config('gitlab-api-client.exceptions') == true) {
            $error_message = self::parseErrorMessage($response);

            // The URL is kept exactly as it was requested so that it can be reproduced verbatim. A
            // percent encoded path or query string is hard to read, so a decoded copy is appended
            // when it differs. The decoded URL is for display only and is never used on its own,
            // because decoding a `%2F` produces a URL that the API routes to a different endpoint.
            $decoded_url = urldecode($url);

            $message = implode(' ', array_filter([
                Str::upper($method),
                $response->status->code,
                $url,
                $error_message ? '(Reason) ' . $error_message : null,
                $decoded_url !== $url ? '(Decoded) ' . $decoded_url : null,
            ]));

            switch ($response->status->code) {
                case 400:
                    throw new BadRequestException($message);
                case 401:
                    $message = implode(' ', [
                        'The `GITLAB_API_TOKEN` has been configured but is invalid.',
                        '(Reason) This usually happens if it does not exist, expired, or does not have permissions.',
                        '(Solution) Please generate a new API Token and update the variable in your `.env` file.',
                    ]);
                    throw new UnauthorizedException($message);
                case 403:
                    throw new ForbiddenException($message);
                case 404:
                    throw new NotFoundException($message);
                case 405:
                    throw new MethodNotAllowedException($message);
                case 409:
                    throw new ConflictException($message);
                case 412:
                    throw new PreconditionFailedException($message);
                case 422:
                    throw new UnprocessableException($message);
                case 429:
                    throw new RateLimitException($message);
                case 500:
                    throw new ServerErrorException($message);
                case 503:
                    throw new ServiceUnavailableException($message);
                case 520:
                    throw new CloudflareUnknownErrorException($message);
                case 521:
                    throw new CloudflareConnectionRefusedException($message);
                case 522:
                    throw new CloudflareRequestTimeoutException($message);
                case 523:
                    throw new CloudflareConnectionUnreachableException($message);
                case 524:
                    throw new CloudflareResponseTimeoutException($message);
                case 525:
                    throw new CloudflareSslHandshakeException($message);
                case 526:
                    throw new CloudflareSslCertificateException($message);
                case 530:
                    throw new CloudflareInternalErrorException($message);
                default:
                    // A status code without its own exception (ex. a 410, 501, or 502) is treated as the x00 status
                    // code of its range, as RFC 9110 15 requires for an unrecognized status code, so that every 4xx
                    // and 5xx response throws an exception.
                    if ($response->status->clientError) {
                        throw new BadRequestException($message);
                    }
                    if ($response->status->serverError) {
                        throw new ServerErrorException($message);
                    }
            }
        }
    }

    /**
     * Create a log entry for an API call if 20 percent or less of the rate limit remains, and optionally sleep
     *
     * The sleep is off by default (`rate_limit.approaching_sleep_seconds` is `0`), because a sync that sends
     * thousands of requests would wait for that many seconds before every request near the end of the window. A 429
     * response is retried after its `Retry-After` header instead (see sendRequest()).
     *
     * @param  string       $method    The lowercase name of the method that calls this function (ex. `get`)
     * @param  string       $url       The URL of the API call including the concatenated base URL and URI
     * @param  ApiResponse  $response  The HTTP response formatted with $this->parseApiResponse()
     */
    private static function checkIfRateLimitApproaching(
        string $method,
        string $url,
        object $response
    ): void {
        $rate_limit_remaining = null;
        $percent_remaining = null;
        if (isset($response->headers['RateLimit-Remaining'])) {
            $rate_limit_remaining = (int) $response->headers['RateLimit-Remaining'];
            $rate_limit = (int) $response->headers['RateLimit-Limit'];
            $percent_remaining = round(($rate_limit_remaining / $rate_limit) * 100);
        } elseif (isset($response->headers['ratelimit-remaining'])) {
            $rate_limit_remaining = (int) $response->headers['ratelimit-remaining'];
            $rate_limit = (int) $response->headers['ratelimit-limit'];
            $percent_remaining = round(($rate_limit_remaining / $rate_limit) * 100);
        }

        if ($rate_limit_remaining && $percent_remaining <= 20) {
            $sleep_seconds = max(0, (int) config('gitlab-api-client.rate_limit.approaching_sleep_seconds', 0));

            AuditLog::create(
                event_type: 'gitlab.api.rate-limit.approaching',
                level: 'critical',
                message: implode(' ', array_filter([
                    'Rate Limit Approaching (' . $percent_remaining . '% Remaining).',
                    $sleep_seconds > 0
                        ? 'Sleeping for ' . $sleep_seconds . ' seconds between requests to let the API catch a breath.'
                        : null,
                ])),
                metadata: [
                    'gitlab_rate_limit_limit' => $response->headers['RateLimit-Limit'] ?? null,
                    'gitlab_rate_limit_percent' => $percent_remaining,
                    'gitlab_rate_limit_remaining' => $response->headers['RateLimit-Remaining'] ?? null,
                    'gitlab_rate_limit_used' => $response->headers['RateLimit-Observed'] ?? null,
                    'sleep_seconds' => $sleep_seconds,
                    'url' => $url,
                ],
                method: $method,
                transaction: false
            );

            if ($sleep_seconds > 0) {
                Sleep::for($sleep_seconds)->seconds();
            }
        }
    }

    /**
     * Create an error log entry for an API call if the rate limit remaining is equal to zero (0) or one (1),
     * indicating that this is the last request that will be successful.
     *
     * The response that used the last request is returned to the caller. The next request receives a 429 response,
     * which is retried after its `Retry-After` header (see sendRequest()), or throws a RateLimitException.
     *
     * @param  string       $method    The upstream method that invoked this method for traceability
     *                                 Ex. __METHOD__
     * @param  string       $url       The URL of the API call including the concatenated base URL and URI
     * @param  ApiResponse  $response  The HTTP response formatted with $this->parseApiResponse()
     */
    private static function checkIfRateLimitExceeded(
        string $method,
        string $url,
        object $response
    ): void {

        $rate_limit_remaining = null;
        $percent_remaining = null;
        if (isset($response->headers['RateLimit-Remaining'])) {
            $rate_limit_remaining = (int) $response->headers['RateLimit-Remaining'];
            $rate_limit = (int) $response->headers['RateLimit-Limit'];
            $percent_remaining = round(($rate_limit_remaining / $rate_limit) * 100);
        } elseif (isset($response->headers['ratelimit-remaining'])) {
            $rate_limit_remaining = (int) $response->headers['ratelimit-remaining'];
            $rate_limit = (int) $response->headers['ratelimit-limit'];
            $percent_remaining = round(($rate_limit_remaining / $rate_limit) * 100);
        }

        if ($rate_limit_remaining && $rate_limit_remaining <= 1) {
            AuditLog::create(
                event_type: 'gitlab.api.rate-limit.exceeded',
                level: 'critical',
                message: implode(' ', [
                    'Rate Limit Exceeded.',
                    'The next request waits for the Retry-After header of the 429 response or throws a RateLimitException.',
                ]),
                metadata: [
                    'gitlab_rate_limit_limit' => $response->headers['RateLimit-Limit'] ?? null,
                    'gitlab_rate_limit_percent' => $percent_remaining,
                    'gitlab_rate_limit_remaining' => $response->headers['RateLimit-Remaining'] ?? null,
                    'gitlab_rate_limit_used' => $response->headers['RateLimit-Observed'] ?? null,
                    'gitlab_rate_limit_reset_timestamp' => $response->headers['RateLimit-Reset'] ?? null,
                    'gitlab_rate_limit_reset_datetime' => $response->headers['RateLimit-ResetTime'] ?? null,
                    'url' => $url,
                ],
                method: $method,
                transaction: true
            );
        }
    }

    /**
     * Where an exception was thrown, without the arguments of each call
     *
     * PHP keeps the arguments of each call in a trace when `zend.exception_ignore_args` is off, and the arguments of
     * this client's methods include the connection array, which holds the credential. Only each frame's location is
     * kept, so a logged trace never carries the connection.
     *
     * @return list<array<string, mixed>>
     */
    private static function traceWithoutArguments(RequestException $exception): array
    {
        return array_map(
            fn (array $frame): array => array_intersect_key($frame, array_flip(['file', 'line', 'class', 'function', 'type'])),
            $exception->getTrace()
        );
    }
}
