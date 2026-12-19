<?php

use BoldlyGrow\Gitlab\ApiClient;
use BoldlyGrow\Gitlab\Exceptions\ConfigurationException;
use BoldlyGrow\Gitlab\Exceptions\RateLimitException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

// GitLab returns a 429 with a Retry-After header in seconds when a rate limit is exceeded.
// https://docs.gitlab.com/security/rate_limits/#rate-limiting-responses

it('waits for the Retry-After seconds and retries a rate limited request', function (string $client_method) {
    Http::fake([
        'gitlab.example.com/api/v4/groups/1/members*' => Http::sequence()
            ->push(['message' => '429 Too Many Requests'], 429, ['Retry-After' => '7'])
            ->push(['id' => 2], 200),
    ]);

    $response = ApiClient::{$client_method}(uri: 'groups/1/members');

    expect($response->status->code)->toBe(200);
    expect(Http::recorded())->toHaveCount(2);
    Sleep::assertSequence([Sleep::for(7000)->milliseconds()]);

    [$entry] = loggedEvents('gitlab.api.' . $client_method . '.retrying');
    expect($entry['context']['metadata'])->toMatchArray([
        'attempt' => 1,
        'delay_ms' => 7000,
        'status_code' => 429,
    ]);
})->with(['get', 'post', 'put', 'delete']);

it('reads a Retry-After header that is an HTTP date', function () {
    Carbon::setTestNow('2026-11-25 12:00:00');
    Http::fake([
        'gitlab.example.com/api/v4/user*' => Http::sequence()
            ->push([], 429, ['Retry-After' => 'Wed, 25 Nov 2026 12:00:05 GMT'])
            ->push(['id' => 1], 200),
    ]);

    ApiClient::get(uri: 'user');

    // The date is compared with the system clock, so the delay is at most five seconds.
    Sleep::assertSleptTimes(1);
    expect(loggedEvents('gitlab.api.get.retrying')[0]['context']['metadata']['delay_ms'])->toBeLessThanOrEqual(5000);
});

it('backs off exponentially when a rate limited response has no Retry-After header', function () {
    Http::fake([
        'gitlab.example.com/api/v4/user*' => Http::sequence()
            ->push([], 429)
            ->push([], 429)
            ->push(['id' => 1], 200),
    ]);

    $response = ApiClient::get(uri: 'user');

    expect($response->status->code)->toBe(200);
    Sleep::assertSequence([
        Sleep::for(1000)->milliseconds(),
        Sleep::for(2000)->milliseconds(),
    ]);
});

it('throws a RateLimitException after the last attempt is rate limited', function () {
    Http::fake([
        'gitlab.example.com/api/v4/user*' => Http::response([], 429, ['Retry-After' => '1']),
    ]);

    expect(fn () => ApiClient::get(uri: 'user'))->toThrow(RateLimitException::class);
    expect(Http::recorded())->toHaveCount(3);
    Sleep::assertSleptTimes(2);
});

it('does not wait for a Retry-After longer than the maximum delay', function () {
    Http::fake([
        'gitlab.example.com/api/v4/user*' => Http::response([], 429, ['Retry-After' => '3600']),
    ]);

    expect(fn () => ApiClient::get(uri: 'user'))->toThrow(RateLimitException::class);
    expect(Http::recorded())->toHaveCount(1);
    Sleep::assertNeverSlept();
});

it('caps the exponential backoff at the maximum delay', function () {
    config()->set('gitlab-api-client.retry.max_attempts', 5);
    config()->set('gitlab-api-client.retry.base_delay_ms', 30000);
    Http::fake([
        'gitlab.example.com/api/v4/user*' => Http::response([], 503),
    ]);

    expect(fn () => ApiClient::get(uri: 'user'))->toThrow(Exception::class);
    Sleep::assertSequence([
        Sleep::for(30000)->milliseconds(),
        Sleep::for(60000)->milliseconds(),
        Sleep::for(60000)->milliseconds(),
        Sleep::for(60000)->milliseconds(),
    ]);
});

it('retries a transient server error for GET, PUT, and DELETE requests', function (string $client_method, int $status) {
    Http::fake([
        'gitlab.example.com/api/v4/projects/123*' => Http::sequence()
            ->push(['message' => 'Failed'], $status)
            ->push(['id' => 123], 200),
    ]);

    $response = ApiClient::{$client_method}(uri: 'projects/123');

    expect($response->status->code)->toBe(200);
    expect(Http::recorded())->toHaveCount(2);
})->with(['get', 'put', 'delete'])->with([500, 502, 503, 504, 520, 522, 524]);

it('never retries a POST request after a server error', function (int $status) {
    Http::fake([
        'gitlab.example.com/api/v4/groups/1/access_tokens/self/rotate' => Http::response(['message' => 'Failed'], $status),
    ]);

    expect(fn () => ApiClient::post(uri: 'groups/1/access_tokens/self/rotate'))->toThrow(Exception::class);
    expect(Http::recorded())->toHaveCount(1);
    Sleep::assertNeverSlept();
})->with([500, 502, 503, 520]);

it('does not retry a server error that is not transient', function (int $status) {
    Http::fake([
        'gitlab.example.com/api/v4/user*' => Http::response(['message' => 'Failed'], $status),
    ]);

    expect(fn () => ApiClient::get(uri: 'user'))->toThrow(Exception::class);
    expect(Http::recorded())->toHaveCount(1);
})->with([501, 525, 526]);

it('does not retry a client error', function (int $status) {
    Http::fake([
        'gitlab.example.com/api/v4/user*' => Http::response(['message' => 'Failed'], $status),
    ]);

    expect(fn () => ApiClient::get(uri: 'user'))->toThrow(Exception::class);
    expect(Http::recorded())->toHaveCount(1);
})->with([400, 401, 403, 404, 409, 422]);

it('turns retries off when the maximum attempts is one', function () {
    config()->set('gitlab-api-client.retry.max_attempts', 1);
    Http::fake([
        'gitlab.example.com/api/v4/user*' => Http::response([], 503),
    ]);

    expect(fn () => ApiClient::get(uri: 'user'))->toThrow(Exception::class);
    expect(Http::recorded())->toHaveCount(1);
    Sleep::assertNeverSlept();
});

it('retries a rate limited page of a paginated request', function () {
    Http::fake([
        'gitlab.example.com/api/v4/projects?per_page=100' => Http::response([['id' => 1]], 200, [
            'Link' => '<https://gitlab.example.com/api/v4/projects?page=2&per_page=100>; rel="next"',
            'X-Next-Page' => '2',
        ]),
        'gitlab.example.com/api/v4/projects?page=2&per_page=100' => Http::sequence()
            ->push([], 429, ['Retry-After' => '2'])
            ->push([['id' => 2]], 200, ['X-Next-Page' => '']),
    ]);

    $response = ApiClient::get(uri: 'projects');

    expect(collect($response->data)->pluck('id')->all())->toBe([1, 2]);
    Sleep::assertSequence([Sleep::for(2000)->milliseconds()]);
});

it('does not sleep when the rate limit is approaching by default', function () {
    Http::fake([
        'gitlab.example.com/api/v4/user*' => Http::response(['id' => 1], 200, [
            'RateLimit-Limit' => '2000',
            'RateLimit-Remaining' => '100',
        ]),
    ]);

    ApiClient::get(uri: 'user');

    Sleep::assertNeverSlept();
    [$entry] = loggedEvents('gitlab.api.rate-limit.approaching');
    expect($entry['message'])->toEndWith('Rate Limit Approaching (5% Remaining).');
    expect($entry['context']['metadata']['sleep_seconds'])->toBe(0);
});

it('sleeps when the rate limit is approaching and the sleep is configured', function () {
    config()->set('gitlab-api-client.rate_limit.approaching_sleep_seconds', 10);
    Http::fake([
        'gitlab.example.com/api/v4/user*' => Http::response(['id' => 1], 200, [
            'RateLimit-Limit' => '2000',
            'RateLimit-Remaining' => '100',
        ]),
    ]);

    ApiClient::get(uri: 'user');

    Sleep::assertSequence([Sleep::for(10)->seconds()]);
});

it('returns the response that used the last request of the rate limit instead of throwing', function () {
    Http::fake([
        'gitlab.example.com/api/v4/groups/1/members' => Http::response(['id' => 2], 201, [
            'RateLimit-Limit' => '2000',
            'RateLimit-Remaining' => '1',
        ]),
    ]);

    $response = ApiClient::post(uri: 'groups/1/members', data: ['user_id' => 2, 'access_level' => 30]);

    expect($response->status->code)->toBe(201);
    expect(loggedEvents('gitlab.api.rate-limit.exceeded'))->toHaveCount(1);
});

it('accepts any token without whitespace when the token prefix is custom', function (string $token) {
    Http::fake([
        'gitlab.example.com/api/v4/user*' => Http::response(['id' => 1]),
    ]);

    ApiClient::get(uri: 'user', connection: gitlabConnection(['token' => $token, 'token_prefix' => 'custom']));

    /** @var Request $request */
    [$request] = Http::recorded()->sole();
    expect($request->header('Authorization'))->toBe(['Bearer ' . $token]);
})->with([
    'custom prefix' => 'acme-' . str_repeat('x', 20),
    'no prefix' => str_repeat('y', 26),
    'glpat token' => 'glpat-' . str_repeat('z', 20),
]);

it('uses the token prefix from the config when no connection array is passed', function () {
    config()->set('gitlab-api-client.token', 'acme-' . str_repeat('x', 20));
    config()->set('gitlab-api-client.token_prefix', 'custom');
    Http::fake([
        'gitlab.example.com/api/v4/user*' => Http::response(['id' => 1]),
    ]);

    ApiClient::get(uri: 'user');

    Http::assertSentCount(1);
});

it('rejects a custom prefix token that is empty or has whitespace', function (string $token) {
    expect(fn () => ApiClient::get(uri: 'user', connection: gitlabConnection(['token' => $token, 'token_prefix' => 'custom'])))
        ->toThrow(ConfigurationException::class);

    Http::assertNothingSent();
})->with([
    'empty' => '',
    'space' => 'acme token',
    'newline' => "acme-token\r\nX-Injected: 1",
]);

it('rejects a token without the glpat prefix when the token prefix is not set', function () {
    expect(fn () => ApiClient::get(uri: 'user', connection: gitlabConnection(['token' => 'acme-' . str_repeat('x', 20)])))
        ->toThrow(ConfigurationException::class, 'The token field format is invalid.');
});

it('rejects an unknown token prefix', function () {
    expect(fn () => ApiClient::get(uri: 'user', connection: gitlabConnection(['token_prefix' => 'other'])))
        ->toThrow(ConfigurationException::class, 'The selected token prefix is invalid.');
});

it('sends the same User-Agent header on every request', function () {
    Http::fake([
        'gitlab.example.com/api/v4/user*' => Http::response(['id' => 1]),
    ]);

    ApiClient::get(uri: 'user');
    ApiClient::get(uri: 'user');

    $agents = Http::recorded()->map(fn (array $pair) => $pair[0]->header('User-Agent')[0]);
    expect($agents->unique())->toHaveCount(1);
    expect($agents->first())->toContain('boldlygrow/gitlab-api-client');
});

it('never retries a request that fails to connect', function () {
    Http::fake([
        'gitlab.example.com/api/v4/groups/1/access_tokens/self/rotate' => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
    ]);

    expect(fn () => ApiClient::post(uri: 'groups/1/access_tokens/self/rotate'))
        ->toThrow(ConnectionException::class);
    Sleep::assertNeverSlept();
});
