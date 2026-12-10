<?php

namespace Keloola\Quota\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Translation\TranslationServiceProvider;
use Keloola\Quota\Http\Middleware\CheckStorageQuota;
use Keloola\Quota\Http\Middleware\SetServiceQuotaContext;
use Keloola\Quota\Tests\Support\ServiceQuotaHttpFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class CheckStorageQuotaTest extends TestCase
{
    private ServiceQuotaHttpFixture $fixture;

    private Factory $http;

    private array $quota;

    private int $status = 200;

    private bool $timeout = false;

    private int $calls = 0;

    private array $options = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = new ServiceQuotaHttpFixture($this->http = new Factory, ['app.locale' => 'en', 'app.fallback_locale' => 'en']);
        $this->fixture->app->instance('request', Request::create('/'));
        $this->fixture->app->register(TranslationServiceProvider::class);
        $this->fixture->database->schema()->create('quota_test_business_writes', function (Blueprint $table) {
            $table->id();
            $table->string('message');
        });
        $this->http->preventStrayRequests();
        config(['keloola-quota.storage.service_code' => 'keloola-file', 'keloola-quota.storage.shared_metric_code' => 'storage_space',
            'keloola-quota.storage.check_timeout' => 2, 'keloola-quota.storage.connect_timeout' => 1]);
        $this->quota = ['organization_id' => '11111111-1111-4111-8111-111111111111', 'service_code' => 'keloola-file',
            'metric' => ['code' => 'storage_space', 'name' => 'Storage', 'measurement_type' => 'snapshot', 'unit' => 'byte'],
            'usage_status' => 'ready', 'availability' => 'ready', 'is_unlimited' => false,
            'limit' => 100, 'used' => 99, 'reserved' => 0, 'available' => 1,
            'grants' => [], 'usage_by_app' => [], 'resets_at' => null, 'as_of' => '2026-12-10T00:00:00Z'];
        $this->http->fake(function ($request, array $options) {
            $this->options[] = $options;
            if ($this->timeout) {
                throw new ConnectionException('PRIVATE token diagnostic');
            }

            return $this->http->response($this->status === 200 ? ['status' => 'ok', 'data' => $this->quota] : ['code' => 'unavailable', 'message' => 'PRIVATE diagnostic'], $this->status);
        });
    }

    protected function tearDown(): void
    {
        $this->fixture->close();
        parent::tearDown();
    }

    private function request(string $shape = 'nested'): Request
    {
        $files = match ($shape) {
            'none' => [],
            'single' => ['attachment' => UploadedFile::fake()->create('invoice.pdf', 100)],
            'array' => ['attachments' => [UploadedFile::fake()->create('invoice.pdf', 100), UploadedFile::fake()->create('bill.pdf', 200)]],
            default => ['invoices' => [0 => ['attachments' => [UploadedFile::fake()->create('invoice.pdf', 100)]], 1 => ['attachments' => [UploadedFile::fake()->create('bill.pdf', 200)]]]],
        };
        $request = Request::create('/invoices', 'POST', ['invoices' => [0 => ['number' => 'INV-001'], 1 => ['number' => 'INV-002']],
            'app_id' => 999, 'organization_id' => 'foreign', 'company_id' => 999], [], $files, ['HTTP_AUTHORIZATION' => 'Bearer fixture.alice.token']);
        $this->fixture->app->instance('request', $request);
        $request->attributes->set(SetServiceQuotaContext::APP_ATTRIBUTE, 2);
        $request->attributes->set(SetServiceQuotaContext::ORGANIZATION_ATTRIBUTE, '11111111-1111-4111-8111-111111111111');
        $request->allFiles(); // Exercise Laravel's converted-file cache populated before the middleware.

        return $request;
    }

    private function handle(Request $request, bool $filesExpected, ?Response $response = null): Response
    {
        $original = $request->allFiles();
        $beforeInputs = $request->input();

        return (new CheckStorageQuota)->handle($request, function ($next) use ($request, $original, $beforeInputs, $filesExpected, $response) {
            $this->calls++;
            $this->assertSame($request, $next);
            $this->assertSame($beforeInputs, $next->input());
            $this->assertSame(2, $next->attributes->get(SetServiceQuotaContext::APP_ATTRIBUTE));
            $this->assertSame($filesExpected ? $original : [], $next->allFiles());
            if (! $filesExpected) {
                $this->assertSame([], $next->files->all());
                $this->assertFalse($next->hasFile('invoices.0.attachments'));
                $this->assertNull($next->file('invoices.1.attachments.0'));
            }
            $this->fixture->database->table('quota_test_business_writes')->insert(['message' => 'Saved']);

            return $response ?? response()->json(['message' => 'Saved', 'data' => ['invoice' => 'INV-001']], 201);
        });
    }

    public static function shapes(): array
    {
        return [['single'], ['array'], ['nested']];
    }

    #[DataProvider('shapes')]
    public function test_positive_remainder_allows_larger_single_array_and_nested_uploads(string $shape): void
    {
        $response = $this->handle($this->request($shape), true);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('Saved', $response->getData(true)['message']);
        $this->assertSame(1, $this->calls);
        $this->http->assertSent(fn ($r) => $r->method() === 'GET' && $r['app_id'] === 2
            && $r['organization_id'] === $this->quota['organization_id'] && str_contains($r->url(), '/api/services/keloola-file/quota/v1/check/storage_space'));
        $this->assertFalse($this->fixture->database->schema()->hasTable('service_quota_operations'));
        $this->assertFalse($this->fixture->database->schema()->hasTable('service_quota_outbox'));
    }

    #[DataProvider('shapes')]
    public function test_exhausted_quota_skips_only_uploads_and_still_saves_transaction(string $shape): void
    {
        $this->quota['available'] = 0;
        $this->quota['availability'] = 'depleted';
        $response = $this->handle($this->request($shape), false);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(['invoice' => 'INV-001'], $response->getData(true)['data']);
        $this->assertSame('Saved. Storage quota exceeded, attachments were not uploaded.', $response->getData(true)['message']);
        $this->assertSame(1, $this->fixture->database->table('quota_test_business_writes')->count());
        $this->assertSame(1, $this->calls);
    }

    public static function failures(): array
    {
        return [[401], [403], [404], [429], [500], [503]];
    }

    #[DataProvider('failures')]
    public function test_failed_quota_reads_preserve_uploads_and_business_success(int $status): void
    {
        $this->status = $status;
        $response = $this->handle($this->request(), true);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('Saved', $response->getData(true)['message']);
        $this->assertStringNotContainsString('PRIVATE', $response->getContent());
        $this->assertSame(1, $this->calls);
    }

    public function test_timeout_preserves_uploads_and_does_not_change_global_quota_timeouts(): void
    {
        $this->timeout = true;
        $before = config('keloola-quota.sso.timeout');
        $this->assertSame(201, $this->handle($this->request(), true)->getStatusCode());
        $this->assertSame($before, config('keloola-quota.sso.timeout'));
        $this->assertEquals(2, $this->options[0]['timeout']);
        $this->assertEquals(1, $this->options[0]['connect_timeout']);
        $this->assertSame(1, $this->calls);
    }

    public function test_unknown_malformed_and_wrong_metric_are_not_assumed_to_be_exhausted(): void
    {
        $original = $this->quota;
        foreach (['unknown', 'counter', 'megabytes', 'missing'] as $case) {
            $this->quota = $original;
            match ($case) {
                'unknown' => [$this->quota['usage_status'] = 'unavailable', $this->quota['availability'] = 'unavailable', $this->quota['available'] = null],
                'counter' => $this->quota['metric']['measurement_type'] = 'counter',
                'megabytes' => $this->quota['metric']['unit'] = 'MB',
                'missing' => $this->quota = [],
            };
            $response = $this->handle($this->request(), true);
            $this->assertSame('Saved', $response->getData(true)['message']);
        }
    }

    public function test_unlimited_quota_preserves_uploads_and_missing_context_does_not_call_sso(): void
    {
        $this->quota['is_unlimited'] = true;
        $this->quota['limit'] = $this->quota['available'] = null;
        $this->handle($this->request(), true);
        $this->http->assertSentCount(1);
        $request = $this->request();
        $request->attributes->remove(SetServiceQuotaContext::ORGANIZATION_ATTRIBUTE);
        $this->handle($request, true);
        $this->http->assertSentCount(1);
    }

    public function test_requests_without_uploads_never_check_quota(): void
    {
        $this->handle($this->request('none'), false);
        $this->http->assertNothingSent();
    }

    public function test_existing_error_and_non_object_responses_are_not_rewritten(): void
    {
        $this->quota['available'] = 0;
        foreach ([response()->json(['message' => 'Business rejected'], 422), new Response('download'), response()->json(['one', 'two'])] as $original) {
            $body = $original->getContent();
            $response = $this->handle($this->request(), false, $original);
            $this->assertSame($original, $response);
            $this->assertSame($body, $response->getContent());
        }
    }

    public function test_quota_and_diagnostic_failures_cannot_stop_the_transaction(): void
    {
        $this->timeout = true;
        Log::swap(new class extends NullLogger
        {
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                throw new RuntimeException('Synthetic diagnostic failure');
            }
        });
        $this->assertSame(201, $this->handle($this->request(), true)->getStatusCode());
        $this->assertSame(1, $this->calls);
    }

    public function test_package_registers_an_opt_in_storage_middleware_alias(): void
    {
        $this->assertSame(CheckStorageQuota::class, $this->fixture->router->getMiddleware()['keloola.quota.storage']);
    }

    public function test_cookie_credentials_are_used_only_when_the_bearer_is_absent(): void
    {
        $request = $this->request();
        $request->headers->remove('Authorization');
        $request->cookies->set('token', 'fixture.cookie.token');
        $this->handle($request, true);
        $this->http->assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer fixture.cookie.token'));
    }

    public function test_localization_and_host_warning_override_are_available_without_accounting(): void
    {
        $this->quota['available'] = 0;
        $this->fixture->app->make('translator')->setLocale('id');
        $response = $this->handle($this->request(), false);
        $this->assertSame('Saved. Kuota penyimpanan habis, lampiran tidak diunggah.', $response->getData(true)['message']);
        $this->fixture->app->make('translator')->addLines(['attachments.skipped' => 'Attachments skipped.'], 'id');
        config(['keloola-quota.storage.warning_translation' => 'attachments.skipped']);
        $response = $this->handle($this->request(), false);
        $this->assertSame('Saved. Attachments skipped.', $response->getData(true)['message']);
    }

    public function test_service_and_metric_codes_are_configurable_without_a_local_quota_table(): void
    {
        config(['keloola-quota.storage.service_code' => 'shared-files', 'keloola-quota.storage.shared_metric_code' => 'stored-bytes']);
        $this->quota['service_code'] = 'shared-files';
        $this->quota['metric']['code'] = 'stored-bytes';
        $this->handle($this->request(), true);
        $this->http->assertSent(fn ($request) => str_contains($request->url(), '/api/services/shared-files/quota/v1/check/stored-bytes'));
        $this->assertFalse($this->fixture->database->schema()->hasTable('service_quota_operations'));
    }

    public function test_business_exception_is_not_swallowed_or_retried(): void
    {
        $count = 0;
        try {
            (new CheckStorageQuota)->handle($this->request(), function () use (&$count) {
                $count++;
                throw new RuntimeException('Business failure');
            });
            $this->fail('The business failure must propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('Business failure', $e->getMessage());
            $this->assertSame(1, $count);
        }
    }
}
