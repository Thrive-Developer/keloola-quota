<?php

namespace Keloola\Quota\Tests;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Keloola\Quota\Exceptions\ServiceQuotaContextException;
use Keloola\Quota\Http\Middleware\SetServiceQuotaContext;
use Keloola\Quota\Services\QuotaManager;
use Keloola\Quota\Support\ServiceQuotaContext;
use LogicException;
use PHPUnit\Framework\TestCase;

class ServiceQuotaContextTest extends TestCase
{
    private const ORG = '11111111-1111-4111-8111-111111111111';

    private const OTHER_ORG = '22222222-2222-4222-8222-222222222222';

    public function test_service_scope_does_not_inherit_the_legacy_app_organization_or_plan(): void
    {
        $manager = (new QuotaManager)->app(9)->for(self::ORG)->plan(12);
        $scope = $manager->service('keloola-file');
        try {
            $scope->context();
            $this->fail('Shared context must not silently inherit a local context.');
        } catch (ServiceQuotaContextException $exception) {
            $this->assertSame('organization_id', $exception->field());
        }
        $context = $scope->app('7')->for(self::OTHER_ORG)->withToken('fixture.user.token')->context();
        $this->assertSame(['organization_id' => self::OTHER_ORG, 'app_id' => 7], $context->parameters());
        $this->assertSame('keloola-file', $context->serviceCode());
    }

    public function test_reusing_a_scope_cannot_replace_another_requests_context(): void
    {
        $root = (new QuotaManager)->service('ai-chat');
        $alice = $root->app(2)->for(self::ORG)->withToken('fixture.alice.token');
        $bob = $root->app(3)->for(self::OTHER_ORG)->withToken('fixture.bob.token');
        $this->assertSame(2, $alice->context()->appId());
        $this->assertSame(self::ORG, $alice->context()->organizationId());
        $this->assertSame('fixture.alice.token', $alice->context()->bearerToken());
        $this->assertSame(3, $bob->context()->appId());
        $this->assertSame('fixture.bob.token', $bob->context()->bearerToken());
        $this->expectException(ServiceQuotaContextException::class);
        $root->context();
    }

    public function test_invalid_context_identifiers_or_header_values_are_rejected_without_echoing_values(): void
    {
        $valid = ['ai-chat', self::ORG, 2, 'fixture.token'];
        foreach ([
            [0, 'https://other.example.test'], [0, '../ai-chat'], [0, ''], [1, ''], [1, 'not-an-org'],
            [2, 0], [2, -1], [2, 1.5], [2, true], [2, ['2']], [2, '9007199254740992'],
            [3, ''], [3, "fixture.token\r\nX-Injected: true"], [3, 'Bearer fixture.token'], [3, ['fixture.token']],
        ] as [$index, $invalid]) {
            $arguments = $valid;
            $arguments[$index] = $invalid;
            try {
                new ServiceQuotaContext(...$arguments);
                $this->fail('Expected invalid context at index '.$index);
            } catch (ServiceQuotaContextException $exception) {
                $this->assertContains($exception->field(), ['service_code', 'organization_id', 'app_id', 'bearer_token']);
                $this->assertStringNotContainsString('fixture.token', $exception->getMessage());
            }
        }
    }

    public function test_json_and_debug_output_omit_bearer_and_php_serialization_is_blocked(): void
    {
        $scope = (new QuotaManager)->service('ai-chat')->app(2)->for(self::ORG)->withToken('fixture.secret.token');
        $context = $scope->context();
        foreach ([$scope, $context] as $object) {
            $this->assertStringNotContainsString('fixture.secret.token', json_encode($object, JSON_THROW_ON_ERROR));
            ob_start();
            var_dump($object);
            $debug = ob_get_clean();
            $this->assertStringNotContainsString('fixture.secret.token', $debug);
            try {
                serialize($object);
                $this->fail('A queued job must not implicitly serialize the login credential.');
            } catch (LogicException $exception) {
                $this->assertStringNotContainsString('fixture.secret.token', $exception->getMessage());
            }
        }
        $this->assertSame('fixture.secret.token', $context->bearerToken());
        $this->assertSame(['service_code' => 'ai-chat', 'organization_id' => self::ORG, 'app_id' => 2], $context->jsonSerialize());
    }

    public function test_middleware_uses_backend_mapped_attributes_and_only_the_current_bearer(): void
    {
        $request = Request::create('/upload', 'POST', ['app_id' => 999, 'organization_id' => self::OTHER_ORG]);
        $request->headers->set('Authorization', 'Bearer fixture.current.token');
        $request->attributes->set(SetServiceQuotaContext::APP_ATTRIBUTE, 2);
        $request->attributes->set(SetServiceQuotaContext::ORGANIZATION_ATTRIBUTE, self::ORG);
        $response = (new SetServiceQuotaContext)->handle($request, function (Request $request) {
            $context = $request->attributes->get(SetServiceQuotaContext::CONTEXT_ATTRIBUTE);
            $this->assertSame(['organization_id' => self::ORG, 'app_id' => 2], $context->parameters());
            $this->assertSame('fixture.current.token', $context->bearerToken());

            return new JsonResponse(['ok' => true]);
        }, 'keloola-file');
        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_middleware_rejects_missing_backend_mapping_despite_user_payload_and_clears_stale_context(): void
    {
        $request = Request::create('/upload', 'POST', ['app_id' => 2, 'organization_id' => self::ORG]);
        $request->headers->set('Authorization', 'Bearer fixture.token');
        $request->attributes->set(SetServiceQuotaContext::CONTEXT_ATTRIBUTE, new ServiceQuotaContext('ai-chat', self::ORG, 2, 'fixture.old.token'));
        $response = (new SetServiceQuotaContext)->handle($request, function () {
            $this->fail('Invalid context must not reach upload/provider code.');
        }, 'ai-chat');
        $this->assertSame(422, $response->getStatusCode());
        $this->assertFalse($request->attributes->has(SetServiceQuotaContext::CONTEXT_ATTRIBUTE));
    }

    public function test_two_requests_cannot_reuse_service_identity_or_cookie_in_place_of_bearer(): void
    {
        $middleware = new SetServiceQuotaContext;
        foreach (['fixture.first.token', null] as $token) {
            $request = Request::create('/upload', 'POST', [], ['token' => 'fixture.cookie.token']);
            $request->attributes->set(SetServiceQuotaContext::APP_ATTRIBUTE, 2);
            $request->attributes->set(SetServiceQuotaContext::ORGANIZATION_ATTRIBUTE, self::ORG);
            if ($token !== null) {
                $request->headers->set('Authorization', 'Bearer '.$token);
            }
            $response = $middleware->handle($request, fn () => new JsonResponse(['ok' => true]), 'ai-chat');
            $this->assertSame($token === null ? 401 : 200, $response->getStatusCode());
            $this->assertSame($token !== null, $request->attributes->has(SetServiceQuotaContext::CONTEXT_ATTRIBUTE));
        }
    }
}
