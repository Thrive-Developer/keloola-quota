<?php

namespace Keloola\Quota\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ServiceQuotaOperation extends Model
{
    use HasUuids;

    protected $table = 'service_quota_operations';

    public function getConnectionName()
    {
        return config('keloola-quota.outbox.connection');
    }

    protected $guarded = [];

    protected $hidden = ['result', 'result_hash', 'fingerprint', 'execution_token'];

    protected $casts = [
        'app_id' => 'integer', 'amount' => 'integer', 'billable' => 'boolean', 'result' => 'array',
        'claim_until' => 'datetime', 'execution_started_at' => 'datetime', 'completed_at' => 'datetime',
        'failed_at' => 'datetime', 'uncertain_at' => 'datetime',
    ];
}
