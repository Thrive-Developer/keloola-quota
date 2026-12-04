<?php

// Test-only consumer host. Uses real package routes/controllers/client, SQLite memory and synthetic identity mapping.
require dirname(__DIR__).'/bootstrap.php';

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Keloola\Quota\Tests\Support\ServiceQuotaHttpFixture;

if (PHP_SAPI !== 'cli-server') {
    throw new RuntimeException('Serve this fixture with php -S on loopback.');
}
$base = getenv('QUOTA_SIM_URL') ?: 'http://127.0.0.1:18748/sso';
if (! str_starts_with($base, 'http://127.0.0.1:')) {
    throw new RuntimeException('Fixture SSO must be a local synthetic simulation.');
}
$fixture = new ServiceQuotaHttpFixture(new Factory, ['keloola-quota.sso.base_url' => $base,
    'keloola-quota.sso.timeout' => 0.35, 'keloola-quota.sso.connect_timeout' => 0.2]);
try {
    $response = $fixture->dispatch(Request::capture());
    $response->send();
} finally {
    $fixture->close();
}
