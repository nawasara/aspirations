<?php

namespace Nawasara\Aspirations\Services\Dashboard;

use Carbon\CarbonInterface;
use Nawasara\Aspirations\Models\Report;

/**
 * Angka satu periode (atau satu PD dalam periode) dari dua himpunan laporan.
 *
 * - `received`: laporan yang DITERIMA dalam periode (menurut `received_at`)
 * - `resolved`: laporan yang SELESAI dalam periode (menurut `verified_at`)
 *
 * Keduanya sengaja terpisah. Laporan Desember yang selesai Januari masuk angka
 * "diterima" Desember dan angka "selesai" Januari; mencampurnya membuat bulan
 * yang sibuk menyelesaikan tunggakan tampak tidak produktif.
 */
class PeriodStats
{
    /**
     * @param  iterable<Report>  $received
     * @param  iterable<Report>  $resolved
     * @return array<string, int|float|null>
     */
    public static function of(iterable $received, iterable $resolved, CarbonInterface $now): array
    {
        $receivedCount = 0;
        $rejected = 0;
        $resolvedOfReceived = 0;
        $lateResponse = 0;
        $responseHours = [];

        foreach ($received as $r) {
            $receivedCount++;

            if ($r->status === Report::STATUS_REJECTED) {
                $rejected++;
            } elseif ($r->status === Report::STATUS_RESOLVED) {
                $resolvedOfReceived++;
            }

            if (ExecutiveMetrics::responseLate($r, $now)) {
                $lateResponse++;
            }

            $h = ExecutiveMetrics::responseHours($r);
            if ($h !== null) {
                $responseHours[] = $h;
            }
        }

        $resolvedCount = 0;
        $onTime = 0;
        $late = 0;
        $resolutionHours = [];
        $verificationHours = [];
        $ratings = [];

        foreach ($resolved as $r) {
            $resolvedCount++;

            $isLate = ExecutiveMetrics::resolvedLate($r);
            if ($isLate === true) {
                $late++;
            } elseif ($isLate === false) {
                $onTime++;
            }

            if (($h = ExecutiveMetrics::resolutionHours($r)) !== null) {
                $resolutionHours[] = $h;
            }
            if (($h = ExecutiveMetrics::verificationHours($r)) !== null) {
                $verificationHours[] = $h;
            }
            if ($r->rating !== null) {
                $ratings[] = (int) $r->rating;
            }
        }

        return [
            'received' => $receivedCount,
            'rejected' => $rejected,
            'resolved' => $resolvedCount,
            // Laporan ditolak dikeluarkan dari penyebut: menolak laporan yang
            // memang bukan aduan (spam, salah alamat) bukan kegagalan menangani.
            'resolution_rate' => self::pct($resolvedOfReceived, $receivedCount - $rejected),
            'resolved_late' => $late,
            'on_time_pct' => self::pct($onTime, $onTime + $late),
            'late_response' => $lateResponse,
            'avg_response_hours' => self::avg($responseHours),
            'avg_resolution_hours' => self::avg($resolutionHours),
            'avg_verification_hours' => self::avg($verificationHours),
            'rating' => self::avg($ratings),
        ];
    }

    /** Persen 0 sampai 100, bulat. Null bila penyebutnya nol. */
    public static function pct(int $part, int $whole): ?int
    {
        return $whole > 0 ? (int) round($part * 100 / $whole) : null;
    }

    /** Rata-rata satu desimal. Null bila tidak ada data, bukan 0. */
    public static function avg(array $values): ?float
    {
        return $values === [] ? null : round(array_sum($values) / count($values), 1);
    }
}
