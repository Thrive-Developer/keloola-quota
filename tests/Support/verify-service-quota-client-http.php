<?php

// Runs the real Illuminate/Guzzle HTTP client against the localhost Postman simulation.
require dirname(__DIR__).'/bootstrap.php';

use Illuminate\Http\Client\Factory;
use Keloola\Quota\Exceptions\ServiceQuotaException;
use Keloola\Quota\Services\ServiceQuotaClient;
use Keloola\Quota\Services\ServiceQuotaScope;
use Keloola\Quota\Support\ServiceQuotaContext;

$base = getenv('QUOTA_SIM_URL') ?: 'http://127.0.0.1:18745/sso';
if (! str_starts_with($base, 'http://127.0.0.1:')) {
    throw new RuntimeException('This verification must target the local synthetic simulation.');
}
$checks = 0;
$verify = function (bool $condition, string $label) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException($label);
    }
    $checks++;
};
$http = new Factory;
$client = new ServiceQuotaClient($http, $base, 0.35, 0.2);
$context = new ServiceQuotaContext('ai-chat', '11111111-1111-4111-8111-111111111111', 2, 'fixture.alice.token');
$scope = (new ServiceQuotaScope('ai-chat', $client))->app($context->appId())->for($context->organizationId())->withToken($context->bearerToken());
$quota = $scope->check('chat');
$verify($quota->isReady() && $quota->available() === 122 && $quota->used() === 40 && $quota->reserved() === 3, 'Authoritative usage and available capacity must stay unchanged.');
$verify(array_map(fn ($g) => $g->sourceType(), $quota->grants()) === ['subscription', 'subscription', 'purchase'], 'Contribution sources must remain distinct.');
$zero = $scope->check('zero');
$verify(! $zero->isUnlimited() && $zero->available() === 0 && $zero->isReady(), 'Zero must not become unlimited or unavailable.');
$unlimited = $scope->check('unlimited');
$verify($unlimited->isUnlimited() && $unlimited->available() === null, 'Unlimited must be explicit.');
$unknown = $scope->check('unknown');
$verify(! $unknown->isReady() && ! $unknown->isUnlimited() && $unknown->available() === null && $unknown->used() === null, 'Unknown usage must not become spendable capacity.');
$grant = $scope->grant('30000000-0000-4000-8000-000000000000');
$verify($grant->sourceType() === 'purchase' && $grant->amount() === 20, 'Grant read must preserve purchase terms.');
$reservation = $scope->reservation('upload:fixture-1');
$verify($reservation->state() === 'held' && $reservation->amount() === 1, 'Read existing reservation without a mutation.');
foreach ([
    ['not-found', 'metric_not_found', 404, false], ['forbidden', 'forbidden', 403, false],
    ['expired', 'invalid_token', 401, false], ['limited', 'rate_limited', 429, true],
    ['down', 'service_unavailable', 503, true], ['html-error', 'request_failed', 502, true],
    ['malformed', 'invalid_response', null, false], ['wrong-org', 'invalid_response', null, false],
    ['redirect', 'request_failed', 302, false], ['slow', 'service_unavailable', null, true],
] as [$metric, $code, $status, $retryable]) {
    try {
        $scope->check($metric);
        throw new RuntimeException('Expected rejection: '.$metric);
    } catch (ServiceQuotaException $exception) {
        $verify($exception->errorCode() === $code && $exception->httpStatus() === $status && $exception->isRetryable() === $retryable, 'Incorrect failure classification: '.$metric);
        $verify($exception->getPrevious() === null && ! str_contains($exception->getMessage(), 'fixture.alice.token'), 'A failure retained credential-bearing HTTP details.');
    }
}
$other = new ServiceQuotaContext('ai-chat', '22222222-2222-4222-8222-222222222222', 7, 'fixture.bob.token');
$client->check($other, 'chat');
$client->check($context, 'chat');
$state = $http->get($base.'/__state')->json('calls');
$verify(is_array($state) && count($state) === 18, 'Unexpected request count; implicit retries or redirects may have occurred.');
$verify(count(array_filter($state, fn ($r) => $r['path'] === '/escape')) === 0, 'The client followed a redirect.');
$last = array_slice($state, -2);
$verify($last[0]['app_id'] === 7 && $last[0]['organization_id'] === $other->organizationId()
    && $last[1]['app_id'] === 2 && $last[1]['organization_id'] === $context->organizationId(), 'Context leaked between calls.');
echo json_encode(['checks' => $checks, 'dependency_requests' => count($state), 'result' => 'passed'], JSON_THROW_ON_ERROR).PHP_EOL;
