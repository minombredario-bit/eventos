<?php

declare(strict_types=1);

namespace App\Dto\Payment;

final class EconomicSummaryDTO
{
    public function __construct(
        public readonly int    $totalCollectedCents,
        public readonly int    $totalPendingCents,
        public readonly int    $totalFailedCents,
        public readonly int    $totalRefundedCents,
        public readonly int    $totalCancelledCents,
        public readonly string $totalCollectedFormatted,
        public readonly string $totalPendingFormatted,
        public readonly string $totalFailedFormatted,
        public readonly string $totalRefundedFormatted,
        public readonly array  $countByStatus,
        public readonly array  $countByType,
        public readonly string $periodStart,
        public readonly string $periodEnd,
    ) {}

    public static function fromRaw(array $summary, string $dateFrom, string $dateTo): self
    {
        $byStatus = $summary['byStatus'] ?? [];
        $byType   = $summary['byType']   ?? [];

        $fmt = fn(int $c) => number_format($c / 100, 2, ',', '.') . ' €';

        $collected = $byStatus['paid']['total']      ?? 0;
        $pending   = $byStatus['pending']['total']   ?? 0;
        $failed    = $byStatus['failed']['total']    ?? 0;
        $refunded  = $byStatus['refunded']['refunded'] ?? 0;
        $collected += ($byStatus['refunded']['total'] ?? 0) - $refunded;
        $cancelled = $byStatus['cancelled']['total'] ?? 0;

        $countByStatus = array_map(fn($v) => $v['count'] ?? 0, $byStatus);

        return new self(
            totalCollectedCents:     $collected,
            totalPendingCents:       $pending,
            totalFailedCents:        $failed,
            totalRefundedCents:      $refunded,
            totalCancelledCents:     $cancelled,
            totalCollectedFormatted: $fmt($collected),
            totalPendingFormatted:   $fmt($pending),
            totalFailedFormatted:    $fmt($failed),
            totalRefundedFormatted:  $fmt($refunded),
            countByStatus:           $countByStatus,
            countByType:             array_map(fn($v) => $v['count'], $byType),
            periodStart:             $dateFrom,
            periodEnd:               $dateTo,
        );
    }
}
