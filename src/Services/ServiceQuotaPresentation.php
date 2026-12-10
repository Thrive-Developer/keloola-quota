<?php

namespace Keloola\Quota\Services;

use Keloola\Quota\Responses\ServiceQuotaSummary;

/** Display hints derived from authoritative quota and SSO service settings, with no quota writes. */
final class ServiceQuotaPresentation
{
    public function fromSummary(ServiceQuotaSummary $quota): array
    {
        $raw = $quota->jsonSerialize();
        $service = $raw['service'] ?? [];
        $warning = $service['warning_threshold_percent'] ?? null;
        $danger = $service['danger_threshold_percent'] ?? null;
        $validThresholds = ($service['code'] ?? null) === $raw['service_code'] && is_int($warning) && is_int($danger)
            && $warning >= 1 && $warning < $danger && $danger <= 100;
        $ready = $quota->isReady();
        $unlimited = $quota->isUnlimited();
        $used = $quota->used();
        $limit = $quota->limit();
        $available = $quota->available();
        $health = match (true) {
            ! $ready => 'unknown',
            $unlimited => 'healthy',
            in_array($quota->availability(), ['depleted', 'over_capacity'], true), $limit === 0 => 'danger',
            ! $validThresholds => 'unknown',
            $used * 100 >= $limit * $danger => 'danger',
            $used * 100 >= $limit * $warning => 'warning',
            default => 'healthy',
        };
        $percent = $used !== null && $limit !== null && $limit > 0 ? round($used / $limit * 100, 2) : null;
        $unit = $quota->metric()['unit'];

        return [
            'health' => $health,
            'warning_threshold_percent' => $validThresholds ? $warning : null,
            'danger_threshold_percent' => $validThresholds ? $danger : null,
            'used_percent' => $percent, 'progress_percent' => $percent === null ? null : min(100, $percent),
            'can_use' => $ready && ($unlimited || ($available !== null && $available > 0)),
            'should_show_dialog' => in_array($health, ['warning', 'danger'], true),
            'display' => [
                'used' => $this->format($used, $unit),
                'limit' => $this->format($limit, $unit),
                'available' => $this->format($available, $unit),
            ],
        ];
    }

    private function format(?int $quantity, string $unit): ?string
    {
        if ($quantity === null) {
            return null;
        }
        if ($unit !== 'byte') {
            return $quantity.' '.$unit;
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $amount = $quantity;
        $index = 0;
        while ($amount >= 1000 && $index < count($units) - 1) {
            $amount /= 1000;
            $index++;
        }

        return rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.').' '.$units[$index];
    }
}
