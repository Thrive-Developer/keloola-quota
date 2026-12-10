<?php

use Illuminate\Support\Facades\Route;
use Keloola\Quota\Http\Controllers\ServiceQuotaCheckController;

Route::group([
    'prefix' => config('keloola-quota.service_routes.prefix', 'api/quota'),
    'middleware' => array_merge(config('keloola-quota.service_routes.middleware', []), ['keloola.quota.service.context']),
], function () {
    Route::get('/services/{serviceCode}/check/{metricCode}', [ServiceQuotaCheckController::class, 'show'])
        ->where(['serviceCode' => '[a-z][a-z0-9_-]{1,63}', 'metricCode' => '[a-z][a-z0-9_-]{1,63}'])
        ->name('quota.service.check');
    Route::get('/services/{serviceCode}/status/{metricCode}', [ServiceQuotaCheckController::class, 'status'])
        ->where(['serviceCode' => '[a-z][a-z0-9_-]{1,63}', 'metricCode' => '[a-z][a-z0-9_-]{1,63}'])
        ->name('quota.service.status');
});
