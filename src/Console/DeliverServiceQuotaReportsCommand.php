<?php

namespace Keloola\Quota\Console;

use Illuminate\Console\Command;
use Keloola\Quota\Services\ServiceQuotaOutbox;
use Keloola\Quota\Services\ServiceQuotaOutboxWorker;

class DeliverServiceQuotaReportsCommand extends Command
{
    protected $signature = 'keloola-quota:deliver-reports {--limit=100 : Maximum due reports (1-1000)}';

    protected $description = 'Deliver due shared quota reports, recovering expired worker claims with stable references.';

    public function handle(): int
    {
        if (! config('keloola-quota.outbox.enabled', false)) {
            $this->info('Shared quota outbox is disabled.');

            return self::SUCCESS;
        }
        $value = (string) $this->option('limit');
        if (! ctype_digit($value) || (int) $value < 1 || (int) $value > 1000) {
            $this->error('Limit must be an integer from 1 to 1000.');

            return self::INVALID;
        }
        if (config('keloola-quota.operations.enabled', false)) {
            $this->laravel->make(\Keloola\Quota\Services\ServiceQuotaOperations::class)->recover();
        }
        $outbox = $this->laravel->make(ServiceQuotaOutbox::class);
        $worker = $this->laravel->make(ServiceQuotaOutboxWorker::class);
        $counts = ['delivered' => 0, 'pending' => 0, 'blocked' => 0, 'skipped' => 0];
        foreach ($outbox->dueIds((int) $value) as $id) {
            $counts[$worker->deliver($id)]++;
        }
        $this->info(json_encode($counts, JSON_THROW_ON_ERROR));

        return $counts['blocked'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
