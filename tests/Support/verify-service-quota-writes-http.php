<?php

// Exercise the actual client against a fresh localhost Postman stand-in. No provider/S3/consumer DB.
require dirname(__DIR__).'/bootstrap.php';

use Illuminate\Http\Client\Factory;
use Keloola\Quota\Exceptions\ServiceQuotaContextException;
use Keloola\Quota\Exceptions\ServiceQuotaException;
use Keloola\Quota\Services\ServiceQuotaClient;
use Keloola\Quota\Services\ServiceQuotaScope;

$base = getenv('QUOTA_SIM_URL') ?: 'http://127.0.0.1:18746/sso';
if (! str_starts_with($base, 'http://127.0.0.1:')) {
    throw new RuntimeException('This verification must target the local synthetic simulation.');
}
$checks = 0;
$expectedRequests = 0;
$verify = function (bool $condition, string $label) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException($label);
    }
    $checks++;
};
$invoke = function (callable $call) use (&$expectedRequests) {
    $expectedRequests++;

    return $call();
};
$error = function (callable $call, string $code, bool $unknown, ?int $status = null) use ($invoke, $verify): void {
    try {
        $invoke($call);
        throw new RuntimeException('Expected '.$code);
    } catch (ServiceQuotaException $exception) {
        $verify($exception->errorCode() === $code && $exception->httpStatus() === $status && $exception->outcomeUnknown() === $unknown, 'Incorrect write failure classification: '.$code);
        $verify($exception->getPrevious() === null && ! str_contains($exception->getMessage(), 'fixture.alice.token'), 'HTTP details retained a credential.');
    }
};
$http = new Factory;
$client = new ServiceQuotaClient($http, $base, 0.35, 0.2);
$org = '11111111-1111-4111-8111-111111111111';
$scope = (new ServiceQuotaScope('ai-chat', $client))->app(2)->for($org)->withToken('fixture.alice.token');
$file = (new ServiceQuotaScope('keloola-file', $client))->app(2)->for($org)->withToken('fixture.alice.token');
$state = fn () => $http->get($base.'/__state')->json();
$quota = $invoke(fn () => $scope->check('chat-runtime'));
$verify($quota->used() === 0 && $quota->reserved() === 0 && $quota->available() === 10, 'New usage should not require reconciliation.');

// SSO stores the hold BEFORE delaying its acknowledgement. The client must not compensate or invent a ref.
$error(fn () => $scope->reserve('chat-runtime', 1, 'slow:reserve-1', 'request:slow-1'), 'service_unavailable', true);
$afterTimeout = $state();
$verify(count($afterTimeout['writes']['reservations']) === 1 && $afterTimeout['writes']['reservations'][0]['state'] === 'held', 'Timed-out reserve did not apply at stand-in.');
$reservation = $invoke(fn () => $scope->reservation('slow:reserve-1'));
$verify($reservation->wasCreated() === null && $reservation->state() === 'held', 'Read the ambiguous hold using its original reference.');
$replay = $invoke(fn () => $scope->withToken('fixture.refreshed.token')->reserve('chat-runtime', 1, 'slow:reserve-1', 'request:slow-1'));
$verify($replay->wasCreated() === false && $replay->reference() === 'slow:reserve-1', 'Reserve replay must retain identity after a refreshed token.');
$invoke(fn () => $scope->release('slow:reserve-1', 'result:slow-abandoned'));

// Only a new acknowledged hold starts the illustrative business operation. Its final result is counted once.
$providerRuns = 0;
$new = $invoke(fn () => $scope->reserve('chat-runtime', 1, 'reply:one', 'request:one'));
if ($new->wasCreated() && $new->state() === 'held') {
    $providerRuns++;
}
$error(fn () => $scope->commit('reply:one', 'slow:commit-one', 'stored-reply:one', 1), 'service_unavailable', true);
$afterCommit = $state();
$verify(count($afterCommit['writes']['entries']) === 1, 'Commit should already be applied before timeout.');
$read = $invoke(fn () => $scope->reservation('reply:one'));
$verify($read->state() === 'committed' && $read->completionReference() === 'stored-reply:one', 'Read persisted completion after timeout.');
$commitReplay = $invoke(fn () => $scope->commit('reply:one', 'slow:commit-one', 'stored-reply:one', 1));
$verify($commitReplay->wasCreated() === false && $commitReplay->state() === 'committed', 'Commit replay must not create a second result.');
$quota = $invoke(fn () => $scope->check('chat-runtime'));
$verify($quota->used() === 1 && $quota->reserved() === 0 && $quota->available() === 9, 'One final reply should consume one unit.');
$completedReplay = $invoke(fn () => $scope->reserve('chat-runtime', 1, 'reply:one', 'request:one'));
if ($completedReplay->wasCreated() && $completedReplay->state() === 'held') {
    $providerRuns++;
}
$verify($providerRuns === 1 && $completedReplay->state() === 'committed', 'Reserve replay must not rerun illustrative provider work.');
$error(fn () => $scope->reserve('chat-runtime', 1, 'reply:one', 'request:changed'), 'idempotency_conflict', false, 409);
$error(fn () => $scope->release('reply:one', 'result:late-release'), 'reservation_terminal', false, 409);

$invoke(fn () => $scope->reserve('chat-runtime', 1, 'reply:released', 'request:released'));
$invoke(fn () => $scope->release('reply:released', 'result:released'));
$verify($invoke(fn () => $scope->release('reply:released', 'result:released'))->wasCreated() === false, 'Release replay is not a new event.');
$invoke(fn () => $scope->reserve('chat-runtime', 1, 'reply:uncertain', 'request:uncertain'));
$invoke(fn () => $scope->uncertain('reply:uncertain', 'result:uncertain'));
$verify($invoke(fn () => $scope->uncertain('reply:uncertain', 'result:uncertain'))->wasCreated() === false, 'Uncertain replay is stable.');
$error(fn () => $scope->commit('reply:uncertain', 'result:resolved', 'stored-reply:resolved', 1), 'evidence_required', false, 422);
$invoke(fn () => $scope->commit('reply:uncertain', 'result:resolved', 'stored-reply:resolved', 1, 'evidence:stored-reply'));
$verify($invoke(fn () => $scope->uncertain('reply:uncertain', 'result:uncertain'))->state() === 'committed', 'Replayed uncertain event can show a later verified completion.');
$verify($invoke(fn () => $scope->check('chat-runtime'))->used() === 2, 'Uncertain settlement should consume one additional unit.');

// Storage reserves a maximum, commits verified actual bytes and reports deletion after physical confirmation.
$verify($invoke(fn () => $file->check('storage-runtime'))->used() === 0, 'Storage starts without an inventory gate.');
$invoke(fn () => $file->reserve('storage-runtime', 1024, 'upload:one', 'upload-request:one'));
$invoke(fn () => $file->commit('upload:one', 'upload-result:one', 'file:one', 768));
$storage = $invoke(fn () => $file->check('storage-runtime'));
$verify($storage->used() === 768 && $storage->reserved() === 0 && $storage->available() === 9999232, 'Storage must charge actual base-unit bytes.');
$verify($invoke(fn () => $file->commit('upload:one', 'upload-result:one', 'file:one', 768))->wasCreated() === false, 'Storage commit replay is stable.');
$invoke(fn () => $file->deleteResource('file:one', 'evidence:physical-delete'));
$verify($invoke(fn () => $file->deleteResource('file:one', 'evidence:physical-delete'))->amount() === 768, 'Deletion replay retains the same tombstone.');
$verify($invoke(fn () => $file->check('storage-runtime'))->used() === 0, 'Repeated deletion cannot subtract storage twice.');
$error(fn () => $file->commit('upload:one', 'upload-result:one', 'file:one', 767), 'idempotency_conflict', false, 409);

$bob = $scope->app(7)->for('22222222-2222-4222-8222-222222222222')->withToken('fixture.bob.token');
$verify($invoke(fn () => $bob->check('chat-runtime'))->used() === 0, 'Another organization must retain its own usage.');
$verify($invoke(fn () => $bob->reserve('chat-runtime', 1, 'reply:one', 'request:one'))->wasCreated() === true, 'Reference scope includes organization.');
$verify($invoke(fn () => $bob->reservation('reply:one'))->state() === 'held', 'Other organization can read its own hold.');
$projects = $scope->app(7)->withToken('fixture.projects.token');
$error(fn () => $projects->reservation('reply:one'), 'forbidden', false, 403);
$error(fn () => $projects->commit('reply:one', 'result:other-app', 'stored-reply:one', 1), 'forbidden', false, 403);
$error(fn () => $scope->reserve('chat-runtime', 1, 'down:one', 'request:down'), 'service_unavailable', true, 503);
$error(fn () => $scope->reserve('chat-runtime', 1, 'deny:one', 'request:deny'), 'forbidden', false, 403);
$error(fn () => $scope->reserve('chat-runtime', 1, 'redirect:one', 'request:redirect'), 'request_failed', true, 302);
$error(fn () => $scope->reserve('chat-runtime', 1, 'malformed:one', 'request:malformed'), 'invalid_response', true);
$verify($invoke(fn () => $scope->reservation('malformed:one'))->state() === 'held', 'Malformed acknowledgement can still follow an applied write.');
$invoke(fn () => $scope->release('malformed:one', 'result:malformed-abandoned'));
$error(fn () => $file->reserve('storage-runtime', 10000001, 'upload:too-large', 'upload-request:too-large'), 'quota_exhausted', false, 409);

try {
    $scope->reserve('chat-runtime', '1', 'invalid:amount', 'request:invalid');
    throw new RuntimeException('Invalid quantity was accepted.');
} catch (ServiceQuotaContextException) {
    $checks++;
}
$final = $state();
$verify(count($final['calls']) === $expectedRequests, 'Unexpected request count: retry, compensation, profile or redirect call.');
$verify(count(array_filter($final['calls'], fn ($c) => $c['path'] === '/escape')) === 0, 'Redirect followed.');
$verify(count($final['writes']['entries']) === 2 && array_sum(array_column($final['writes']['entries'], 'amount')) === 2, 'Reply entries duplicated.');
$verify(count($final['writes']['resources']) === 1 && $final['writes']['resources'][0]['state'] === 'deleted', 'Storage deletion must preserve one tombstone.');
$reserveCalls = array_values(array_filter($final['calls'], fn ($c) => $c['method'] === 'PUT' && str_ends_with($c['path'], '/reservations/slow%3Areserve-1')));
$verify(count($reserveCalls) === 2 && $reserveCalls[0]['body'] === $reserveCalls[1]['body'], 'Reservation retry changed its payload or reference.');
$commitCalls = array_values(array_filter($final['calls'], fn ($c) => str_ends_with($c['path'], '/reservation-results/slow%3Acommit-one')));
$verify(count($commitCalls) === 2 && $commitCalls[0]['body'] === $commitCalls[1]['body'], 'Result retry changed its payload or reference.');
echo json_encode(['checks' => $checks, 'dependency_requests' => count($final['calls']), 'illustrative_provider_runs' => $providerRuns, 'reply_entries' => count($final['writes']['entries']), 'storage_tombstones' => count($final['writes']['resources']), 'result' => 'passed'], JSON_THROW_ON_ERROR).PHP_EOL;
