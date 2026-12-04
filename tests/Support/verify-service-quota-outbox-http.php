<?php

// Two separate PHP invocations share only a synthetic SQLite database and the localhost SSO stand-in.
require dirname(__DIR__).'/bootstrap.php';

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Keloola\Quota\Contracts\ServiceQuotaTokenResolver;
use Keloola\Quota\Services\ServiceQuotaClient;
use Keloola\Quota\Services\ServiceQuotaOutboxWorker;
use Keloola\Quota\Support\ServiceQuotaContext;
use Keloola\Quota\Support\ServiceQuotaReport;
use Keloola\Quota\Tests\Support\ServiceQuotaOutboxFixture;

$phase = $argv[1] ?? '';
$path = $argv[2] ?? '';
$base = getenv('QUOTA_SIM_URL') ?: 'http://127.0.0.1:18747/sso';
if (! in_array($phase, ['prepare', 'recover'], true) || ! preg_match('#^/(?:private/)?tmp/sq-pkg-04-[a-zA-Z0-9_.-]+$#D', $path)
    || ! str_starts_with($base, 'http://127.0.0.1:')) {
    throw new RuntimeException('Use prepare/recover, a synthetic /tmp/sq-pkg-04-* SQLite file and localhost simulation.');
}
if (! is_file($path)) {
    if ($phase !== 'prepare') {
        throw new RuntimeException('Prepare the fixture database first.');
    }
    touch($path);
}
CarbonImmutable::setTestNow($phase === 'prepare' ? '2026-12-31 16:59:00 UTC' : '2027-01-01 00:10:00 UTC');
$fixture = new ServiceQuotaOutboxFixture($path);
$checks = 0;
$verify = function (bool $condition, string $label) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException($label);
    }
    $checks++;
};
$http = new Factory;
$client = new ServiceQuotaClient($http, $base, 0.35, 0.2);
$tokens = new class implements ServiceQuotaTokenResolver
{
    public ?string $token = 'fixture.refreshed.token';

    public function resolve(ServiceQuotaReport $report): ?string
    {
        return $this->token;
    }
};
$worker = new ServiceQuotaOutboxWorker($fixture->outbox, $client, $tokens);
$org = '11111111-1111-4111-8111-111111111111';
$context = new ServiceQuotaContext('ai-chat', $org, 2, 'fixture.alice.token');
$fileContext = new ServiceQuotaContext('keloola-file', $org, 2, 'fixture.alice.token');
$report = fn (array $changes = []) => ServiceQuotaReport::fromArray(array_replace([
    'service_code' => 'ai-chat', 'organization_id' => $org, 'app_id' => 2, 'actor_reference' => 'user:52',
    'metric_code' => 'chat-runtime', 'operation' => 'committed', 'reference' => 'slow:outbox-timeout',
    'reservation_reference' => 'reply:outbox-timeout', 'completion_reference' => 'stored:outbox-timeout',
    'actual_amount' => 1, 'evidence_reference' => 'evidence:outbox-timeout',
], $changes));
$timeout = $report();
$crash = $report(['reference' => 'result:outbox-crash', 'reservation_reference' => 'reply:outbox-crash',
    'completion_reference' => 'stored:outbox-crash', 'evidence_reference' => 'evidence:outbox-crash']);
$file = $report(['service_code' => 'keloola-file', 'metric_code' => 'storage-runtime', 'reference' => 'result:outbox-file',
    'reservation_reference' => 'upload:outbox-file', 'completion_reference' => 'file:outbox-file', 'actual_amount' => 768, 'evidence_reference' => 'evidence:outbox-file']);
$deletion = $report(['service_code' => 'keloola-file', 'metric_code' => 'storage-runtime', 'operation' => 'deleted',
    'reference' => 'file:outbox-file', 'reservation_reference' => null, 'completion_reference' => null, 'actual_amount' => null, 'evidence_reference' => 'evidence:outbox-deleted']);
$auth = $report(['reference' => 'result:outbox-auth', 'reservation_reference' => 'reply:outbox-auth',
    'completion_reference' => 'stored:outbox-auth', 'evidence_reference' => 'evidence:outbox-auth']);
$record = fn (ServiceQuotaReport $r, ?string $parent = null) => $fixture->outbox->record($r, $fixture->persist($r), $parent);
$find = function (ServiceQuotaReport $r) use ($fixture): string {
    $id = $fixture->connection->table('service_quota_outbox')->where('idempotency_key', $r->key())->value('id');
    if (! is_string($id)) {
        throw new RuntimeException('Durable report is missing.');
    }

    return $id;
};
try {
    if ($phase === 'prepare') {
        $verify($fixture->connection->table('service_quota_outbox')->count() === 0, 'Prepare requires a new empty database.');
        $client->reserve($context, 'chat-runtime', 1, 'reply:outbox-timeout', 'request:outbox-timeout');
        $id = $record($timeout);
        $verify($worker->deliver($id) === 'pending', 'Timeout after a write must retain pending evidence.');
        $verify($fixture->outbox->inspect($id)['last_error'] === 'service_unavailable', 'Safe pending error code expected.');
        $verify($worker->deliver($id) === 'skipped', 'Backoff must prevent immediate automatic replay.');
        $client->reserve($context, 'chat-runtime', 1, 'reply:outbox-crash', 'request:outbox-crash');
        $crashId = $record($crash);
        $verify($fixture->outbox->claim($crashId) !== null, 'Worker must acquire a durable claim.');
        // Intentionally end this PHP process after the SSO commit and before marking local delivery complete.
        $client->commit($context, 'reply:outbox-crash', 'result:outbox-crash', 'stored:outbox-crash', 1, 'evidence:outbox-crash');
        $verify($fixture->outbox->inspect($crashId)['state'] === 'processing', 'The crash window must retain an unacknowledged claim.');
        $client->reserve($fileContext, 'storage-runtime', 1024, 'upload:outbox-file', 'request:outbox-file');
        $fileId = $record($file);
        $deleteId = $record($deletion, $fileId);
        $verify($worker->deliver($deleteId) === 'skipped', 'Deletion must not overtake the commit report.');
        $client->reserve($context, 'chat-runtime', 1, 'reply:outbox-auth', 'request:outbox-auth');
        $authId = $record($auth);
        $tokens->token = null;
        $verify($worker->deliver($authId) === 'blocked' && $fixture->outbox->inspect($authId)['last_error'] === 'authentication_required', 'Missing auth must retain a blocked report without a network call.');
        $state = $http->get($base.'/__state')->json();
        $verify(count($state['calls']) === 6 && count($state['writes']['entries']) === 2, 'Prepare must apply two SSO commits over six dependency requests.');
        $verify($fixture->connection->table('business_evidence')->count() === 5, 'Business evidence must survive with five reports.');
        echo json_encode(['phase' => $phase, 'checks' => $checks, 'dependency_requests' => count($state['calls']), 'result' => 'passed'], JSON_THROW_ON_ERROR).PHP_EOL;
    } else {
        $verify($fixture->connection->table('business_evidence')->count() === 5, 'Separate process must reopen five durable evidence records.');
        $timeoutId = $find($timeout);
        $crashId = $find($crash);
        $verify($fixture->outbox->inspect($timeoutId)['state'] === 'pending' && $fixture->outbox->inspect($crashId)['state'] === 'processing', 'Pending and processing states must survive restart.');
        $verify($worker->deliver($timeoutId) === 'delivered', 'Timed-out result should replay its original event.');
        $verify($worker->deliver($crashId) === 'delivered', 'Expired worker claim should recover by event replay.');
        $verify($fixture->outbox->inspect($timeoutId)['report'] === $timeout->jsonSerialize(), 'Month boundary must not change the report.');
        $verify($worker->deliver($find($deletion)) === 'skipped', 'Restart must preserve report dependency.');
        $verify($worker->deliver($find($file)) === 'delivered', 'Storage commit must precede deletion.');
        $verify($worker->deliver($find($deletion)) === 'delivered', 'Deletion should settle after its parent commit.');
        $verify($worker->deliver($find($deletion)) === 'skipped', 'Completed deletion must not be sent twice.');
        $verify($fixture->outbox->resume($find($auth)), 'Reconnect should resume the same report.');
        $verify($worker->deliver($find($auth)) === 'delivered', 'A current token must recover the blocked report.');

        $client->reserve($context, 'chat-runtime', 1, 'reply:outbox-uncertain', 'request:outbox-uncertain');
        $uncertain = $report(['operation' => 'uncertain', 'reference' => 'result:outbox-uncertain', 'reservation_reference' => 'reply:outbox-uncertain',
            'completion_reference' => null, 'actual_amount' => null, 'evidence_reference' => 'evidence:outbox-uncertain']);
        $uncertainId = $record($uncertain);
        $verify($worker->deliver($uncertainId) === 'delivered', 'Durable uncertain outcome should keep the hold.');
        $resolved = $report(['reference' => 'result:outbox-resolved', 'reservation_reference' => 'reply:outbox-uncertain',
            'completion_reference' => 'stored:outbox-resolved', 'evidence_reference' => 'evidence:outbox-resolved']);
        $verify($worker->deliver($record($resolved, $uncertainId)) === 'delivered', 'Verified local evidence must resolve an uncertain hold.');

        $client->reserve($context, 'chat-runtime', 1, 'reply:outbox-release', 'request:outbox-release');
        $release = $report(['operation' => 'released', 'reference' => 'result:outbox-released', 'reservation_reference' => 'reply:outbox-release',
            'completion_reference' => null, 'actual_amount' => null, 'evidence_reference' => 'evidence:outbox-released']);
        $verify($worker->deliver($record($release)) === 'delivered', 'Verified no-result evidence should allow a release.');
        $chat = $client->check($context, 'chat-runtime');
        $storage = $client->check($fileContext, 'storage-runtime');
        $verify($chat->used() === 4 && $chat->reserved() === 0, 'Reply commits must count once despite lost acknowledgements and restart.');
        $verify($storage->used() === 0 && $storage->reserved() === 0, 'Deleted storage must not remain charged.');
        $state = $http->get($base.'/__state')->json();
        $verify(count($state['calls']) === 18, 'Unexpected retry, compensation or profile call.');
        $verify(count($state['writes']['entries']) === 4 && count($state['writes']['resources']) === 1
            && $state['writes']['resources'][0]['state'] === 'deleted', 'SSO stand-in should retain four replies and one storage tombstone.');
        foreach (['slow%3Aoutbox-timeout', 'result%3Aoutbox-crash'] as $event) {
            $requests = array_values(array_filter($state['calls'], fn ($r) => str_ends_with($r['path'], '/reservation-results/'.$event)));
            $verify(count($requests) === 2 && $requests[0]['body'] === $requests[1]['body'], 'Recovery changed original event identity/payload.');
        }
        $verify($fixture->connection->table('service_quota_outbox')->where('state', 'delivered')->count() === 8, 'All eight reports should settle.');
        $verify($fixture->connection->table('business_evidence')->count() === 8, 'Reporting must not recreate business evidence.');
        $stored = json_encode($fixture->connection->table('service_quota_outbox')->get());
        $verify(! str_contains($stored, 'fixture.alice.token') && ! str_contains($stored, 'fixture.refreshed.token')
            && ! str_contains($stored, 'Private final result'), 'Outbox retained a token or private business body.');
        echo json_encode(['phase' => $phase, 'checks' => $checks, 'dependency_requests_total' => count($state['calls']), 'delivered_reports' => 8,
            'reply_entries' => count($state['writes']['entries']), 'storage_tombstones' => count($state['writes']['resources']), 'result' => 'passed'], JSON_THROW_ON_ERROR).PHP_EOL;
    }
} finally {
    $fixture->close();
    CarbonImmutable::setTestNow();
}
