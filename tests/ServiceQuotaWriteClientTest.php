<?php

namespace Keloola\Quota\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Keloola\Quota\Exceptions\ServiceQuotaContextException;
use Keloola\Quota\Exceptions\ServiceQuotaException;
use Keloola\Quota\Services\ServiceQuotaClient;
use Keloola\Quota\Services\ServiceQuotaScope;
use PHPUnit\Framework\TestCase;

class ServiceQuotaWriteClientTest extends TestCase
{
    private Factory $http;

    private ServiceQuotaScope $scope;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initializeHttp();
    }

    private function initializeHttp(): void
    {
        $this->http = new Factory;
        $this->http->preventStrayRequests();
        $client = new ServiceQuotaClient($this->http, 'https://sso.example.test', 2, 1);
        $this->scope = (new ServiceQuotaScope('ai-chat', $client))
            ->app(2)->for('11111111-1111-4111-8111-111111111111')->withToken('fixture.alice.token');
    }

    private function reservation(array $changes = []): array
    {
        return array_replace(json_decode(file_get_contents(__DIR__.'/Fixtures/quota-reservation.json'), true, 512, JSON_THROW_ON_ERROR), $changes);
    }

    private function response(array $data, int $status = 201): void
    {
        $this->initializeHttp();
        $this->http->fake(fn () => $this->http->response(['status' => 'ok', 'data' => $data], $status));
    }

    private function failure(callable $call, string $code, bool $unknown, ?int $status = null, bool $retryable = false): void
    {
        try {
            $call();
            $this->fail('Expected '.$code);
        } catch (ServiceQuotaException $exception) {
            $this->assertSame($code, $exception->errorCode());
            $this->assertSame($unknown, $exception->outcomeUnknown());
            $this->assertSame($status, $exception->httpStatus());
            $this->assertSame($retryable, $exception->isRetryable());
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('fixture.alice.token', $exception->getMessage());
        }
    }

    public function test_reserve_sends_json_with_explicit_context_and_distinguishes_creation_from_replay(): void
    {
        $this->http->fakeSequence()
            ->push(['status' => 'ok', 'data' => $this->reservation()], 201)
            ->push(['status' => 'ok', 'data' => $this->reservation()], 200);
        $new = $this->scope->reserve('chat', 1, 'upload:fixture-1', 'request:fixture-1');
        $replay = $this->scope->reserve('chat', 1, 'upload:fixture-1', 'request:fixture-1');
        $this->assertTrue($new->wasCreated());
        $this->assertFalse($replay->wasCreated());
        $this->assertSame('chat', $new->metricCode());
        $this->assertSame('request:fixture-1', $new->requestReference());
        $this->assertNull($new->completionReference());
        $requests = $this->http->recorded();
        $this->assertSame($requests[0][0]->body(), $requests[1][0]->body());
        $this->http->assertSent(function ($request) {
            $this->assertSame('PUT', $request->method());
            $this->assertSame('https://sso.example.test/api/services/ai-chat/quota/v1/reservations/upload%3Afixture-1', $request->url());
            $this->assertSame(['application/json'], $request->header('Content-Type'));
            $this->assertSame(['Bearer fixture.alice.token'], $request->header('Authorization'));
            $this->assertSame(['organization_id' => '11111111-1111-4111-8111-111111111111', 'app_id' => 2,
                'metric_code' => 'chat', 'amount' => 1, 'request_reference' => 'request:fixture-1'], $request->data());

            return true;
        });
        $this->http->assertSentCount(2);
    }

    public function test_replaying_a_completed_reservation_does_not_create_a_new_operation(): void
    {
        $this->response($this->reservation(['state' => 'committed', 'completion_reference' => 'reply:stored-1', 'committed_at' => '2026-12-04T00:01:00Z']), 200);
        $result = $this->scope->reserve('chat', 1, 'upload:fixture-1', 'request:fixture-1');
        $this->assertFalse($result->wasCreated());
        $this->assertSame('committed', $result->state());
        $this->assertSame('reply:stored-1', $result->completionReference());
        $this->http->assertSentCount(1);
    }

    public function test_commit_counts_only_the_explicit_persisted_result_and_sends_optional_evidence(): void
    {
        $this->response($this->reservation(['state' => 'committed', 'completion_reference' => 'reply:stored-1', 'committed_at' => '2026-12-04T00:01:00Z']));
        $result = $this->scope->commit('upload:fixture-1', 'result:commit-1', 'reply:stored-1', 1, 'evidence:reply-1');
        $this->assertSame('committed', $result->state());
        $this->assertTrue($result->wasCreated());
        $this->http->assertSent(function ($request) {
            $this->assertSame('PUT', $request->method());
            $this->assertStringEndsWith('/reservation-results/result%3Acommit-1', $request->url());
            $this->assertSame(['organization_id' => '11111111-1111-4111-8111-111111111111', 'app_id' => 2,
                'reservation_reference' => 'upload:fixture-1', 'outcome' => 'committed',
                'completion_reference' => 'reply:stored-1', 'actual_amount' => 1, 'evidence_reference' => 'evidence:reply-1'], $request->data());

            return true;
        });
        $this->http->assertSentCount(1);
    }

    public function test_release_and_uncertain_send_explicit_null_completion_and_actual_amount(): void
    {
        $this->http->fakeSequence()
            ->push(['status' => 'ok', 'data' => $this->reservation(['state' => 'released', 'released_at' => '2026-12-04T00:01:00Z'])], 201)
            ->push(['status' => 'ok', 'data' => $this->reservation(['state' => 'uncertain'])], 201);
        $this->assertSame('released', $this->scope->release('upload:fixture-1', 'result:release-1', 'evidence:failure')->state());
        $this->assertSame('uncertain', $this->scope->uncertain('upload:fixture-1', 'result:uncertain-1')->state());
        $requests = $this->http->recorded();
        foreach ($requests as [$request]) {
            $this->assertArrayHasKey('completion_reference', $request->data());
            $this->assertNull($request['completion_reference']);
            $this->assertArrayHasKey('actual_amount', $request->data());
            $this->assertNull($request['actual_amount']);
        }
        $this->assertSame('evidence:failure', $requests[0][0]['evidence_reference']);
        $this->assertArrayNotHasKey('evidence_reference', $requests[1][0]->data());
        $this->http->assertSentCount(2);
    }

    public function test_uncertain_event_replay_can_report_a_later_terminal_state(): void
    {
        $this->response($this->reservation(['state' => 'committed', 'completion_reference' => 'reply:stored-1']), 200);
        $result = $this->scope->uncertain('upload:fixture-1', 'result:uncertain-1');
        $this->assertSame('committed', $result->state());
        $this->assertFalse($result->wasCreated());
    }

    public function test_snapshot_base_units_are_sent_as_integers_without_conversion(): void
    {
        $this->response($this->reservation(['metric_code' => 'storage', 'amount' => 5368709120, 'allocations' => []]));
        $result = $this->scope->reserve('storage', 5368709120, 'upload:fixture-1', 'request:fixture-1');
        $this->assertSame(5368709120, $result->amount());
        $this->http->assertSent(fn ($request) => $request['amount'] === 5368709120);
    }

    public function test_deletion_sends_explicit_context_and_evidence_in_query_and_returns_the_tombstone(): void
    {
        $data = ['organization_id' => '11111111-1111-4111-8111-111111111111', 'metric_code' => 'storage',
            'resource_reference' => 'file:stored-1', 'size_bytes' => 2048, 'state' => 'deleted'];
        $this->response($data, 200);
        $first = $this->scope->deleteResource('file:stored-1', 'evidence:deleted-1');
        $second = $this->scope->deleteResource('file:stored-1', 'evidence:deleted-1');
        $this->assertSame('file:stored-1', $first->reference());
        $this->assertSame(2048, $first->amount());
        $this->assertSame($data, $second->jsonSerialize());
        $this->http->assertSent(function ($request) {
            $this->assertSame('DELETE', $request->method());
            $this->assertStringStartsWith('https://sso.example.test/api/services/ai-chat/quota/v1/resources/file%3Astored-1?', $request->url());
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $this->assertSame(['organization_id' => '11111111-1111-4111-8111-111111111111', 'app_id' => '2', 'evidence_reference' => 'evidence:deleted-1'], $query);
            $this->assertSame('', $request->body());

            return true;
        });
        $this->http->assertSentCount(2);
    }

    public function test_invalid_quantities_references_and_incomplete_context_never_reach_sso(): void
    {
        $calls = [];
        foreach ([0, -1, 1.5, '1', true, null, 9007199254740992] as $amount) {
            $calls[] = fn () => $this->scope->reserve('chat', $amount, 'reservation:1', 'request:1');
            $calls[] = fn () => $this->scope->commit('reservation:1', 'result:1', 'reply:1', $amount);
        }
        $calls[] = fn () => $this->scope->reserve('../chat', 1, 'reservation:1', 'request:1');
        $calls[] = fn () => $this->scope->reserve('chat', 1, 'https://elsewhere.test', 'request:1');
        $calls[] = fn () => $this->scope->reserve('chat', 1, 'reservation:1', '');
        $calls[] = fn () => $this->scope->commit('reservation:1', 'result:1', null, 1);
        $calls[] = fn () => $this->scope->release('reservation:1', 'result:1', '');
        $calls[] = fn () => $this->scope->uncertain('reservation:1', '../result');
        $calls[] = fn () => $this->scope->deleteResource('file:1', '');
        $calls[] = fn () => (new ServiceQuotaScope('ai-chat'))->reserve('chat', 1, 'reservation:1', 'request:1');
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('Expected invalid input');
            } catch (ServiceQuotaContextException $exception) {
                $this->assertStringNotContainsString('fixture.alice.token', $exception->getMessage());
            }
        }
        $this->http->assertNothingSent();
    }

    public function test_definitive_failures_and_ambiguous_acknowledgements_are_distinct_without_implicit_retry(): void
    {
        $sequence = $this->http->fakeSequence();
        foreach ([401, 403, 404, 409, 422, 429, 408, 503, 302] as $status) {
            $sequence->push(['code' => 'upstream_error', 'message' => 'fixture.alice.token'], $status);
        }
        foreach ([401, 403, 404, 409, 422, 429, 408, 503, 302] as $status) {
            $this->failure(fn () => $this->scope->reserve('chat', 1, 'upload:fixture-1', 'request:fixture-1'),
                'upstream_error', in_array($status, [408, 503, 302], true), $status, in_array($status, [429, 503], true));
        }
        $this->http->assertSentCount(9);
    }

    public function test_connection_failure_never_releases_the_hold_or_changes_references(): void
    {
        $this->http->fake(fn () => throw new ConnectionException('request with fixture.alice.token'));
        $this->failure(fn () => $this->scope->commit('upload:fixture-1', 'result:1', 'reply:1', 1), 'service_unavailable', true, null, true);
        $this->http->assertNotSent(fn ($request) => str_contains($request->url(), '/resources/') || ($request['outcome'] ?? null) === 'released');
    }

    public function test_incomplete_or_mismatched_write_responses_leave_the_outcome_unknown(): void
    {
        foreach ([
            [], $this->reservation(['organization_id' => '22222222-2222-4222-8222-222222222222']),
            $this->reservation(['service_code' => 'another-service']), $this->reservation(['reference' => 'another:reference']),
            $this->reservation(['metric_code' => 'other_metric']), $this->reservation(['request_reference' => 'another:request']),
            $this->reservation(['amount' => 2]), $this->reservation(['state' => 'new-unknown-state']),
        ] as $data) {
            $this->response($data);
            $this->failure(fn () => $this->scope->reserve('chat', 1, 'upload:fixture-1', 'request:fixture-1'), 'invalid_response', true);
        }
        $this->initializeHttp();
        $this->http->fake(fn () => $this->http->response('invalid JSON', 201));
        $this->failure(fn () => $this->scope->reserve('chat', 1, 'upload:fixture-1', 'request:fixture-1'), 'invalid_response', true);
        $this->response($this->reservation(), 202);
        $this->failure(fn () => $this->scope->reserve('chat', 1, 'upload:fixture-1', 'request:fixture-1'), 'invalid_response', true);
    }

    public function test_result_acknowledgements_cannot_silently_change_the_outcome_or_completion(): void
    {
        $this->response($this->reservation());
        $this->failure(fn () => $this->scope->commit('upload:fixture-1', 'result:1', 'reply:1', 1), 'invalid_response', true);
        $this->response($this->reservation(['state' => 'committed', 'completion_reference' => 'wrong:reply']));
        $this->failure(fn () => $this->scope->commit('upload:fixture-1', 'result:1', 'reply:1', 1), 'invalid_response', true);
        $this->response($this->reservation(['state' => 'committed', 'completion_reference' => 'reply:1']));
        $this->failure(fn () => $this->scope->release('upload:fixture-1', 'result:2'), 'invalid_response', true);
        $this->failure(fn () => $this->scope->uncertain('upload:fixture-1', 'result:3'), 'invalid_response', true);
        $this->response($this->reservation(), 200);
        $this->failure(fn () => $this->scope->uncertain('upload:fixture-1', 'result:3'), 'invalid_response', true);
    }

    public function test_invalid_deletion_acknowledgement_is_not_treated_as_released_capacity(): void
    {
        $data = ['organization_id' => '11111111-1111-4111-8111-111111111111', 'metric_code' => 'storage',
            'resource_reference' => 'file:1', 'size_bytes' => 1, 'state' => 'deleted'];
        foreach ([['organization_id' => '22222222-2222-4222-8222-222222222222'], ['resource_reference' => 'file:2'], ['state' => 'stored'], ['size_bytes' => '1']] as $changes) {
            $this->response(array_replace($data, $changes), 200);
            $this->failure(fn () => $this->scope->deleteResource('file:1', 'evidence:1'), 'invalid_response', true);
        }
    }

    public function test_replayed_write_can_use_a_fresh_token_without_changing_its_payload(): void
    {
        $this->response($this->reservation(), 200);
        $this->scope->reserve('chat', 1, 'upload:fixture-1', 'request:fixture-1');
        $this->scope->withToken('fixture.refreshed.token')->reserve('chat', 1, 'upload:fixture-1', 'request:fixture-1');
        $requests = $this->http->recorded();
        $this->assertSame($requests[0][0]->body(), $requests[1][0]->body());
        $this->assertSame(['Bearer fixture.alice.token'], $requests[0][0]->header('Authorization'));
        $this->assertSame(['Bearer fixture.refreshed.token'], $requests[1][0]->header('Authorization'));
    }
}
