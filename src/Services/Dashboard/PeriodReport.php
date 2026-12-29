<?php

namespace Nawasara\Aspirations\Services\Dashboard;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Nawasara\Aspirations\Models\Report;

/**
 * Laporan Bulanan dan Laporan Tahunan dashboard eksekutif.
 *
 * Murni, seperti OverviewReport. Menerima laporan yang diterima ATAU
 * diselesaikan dalam periode berjalan maupun periode sebelumnya, lalu memilah
 * sendiri berdasarkan bulan dan tahun WIB.
 */
class PeriodReport
{
    /**
     * @param  Collection<int, Report>  $rows
     * @param  string  $month  `YYYY-MM`
     */
    public static function monthly(Collection $rows, string $month, CarbonInterface $now, array $names): array
    {
        $previous = CarbonImmutable::createFromFormat('!Y-m', $month)->subMonth()->format('Y-m');
        $period = fn (?CarbonInterface $at) => $at === null ? null : ExecutiveMetrics::localMonth($at);

        $received = self::receivedIn($rows, $month, $period);
        $resolved = self::resolvedIn($rows, $month, $period);

        return [
            'month' => $month,
            'summary' => [
                'current' => PeriodStats::of($received, $resolved, $now),
                'previous' => PeriodStats::of(
                    self::receivedIn($rows, $previous, $period),
                    self::resolvedIn($rows, $previous, $period),
                    $now,
                ),
            ],
            'daily' => self::daily($received, $resolved, $month),
            'sla' => self::sla($received, $resolved, $now),
            'opd' => self::byOpd($received, $resolved, $now, $names['opd']),
            'categories' => self::categories(
                $received,
                self::receivedIn($rows, $previous, $period),
                $names['category'],
            ),
            'villages' => self::villages($received, $names['village']),
        ];
    }

    /**
     * @param  Collection<int, Report>  $rows
     */
    public static function yearly(Collection $rows, int $year, CarbonInterface $now, array $names): array
    {
        $yearOf = fn (?CarbonInterface $at) => $at === null ? null : substr(ExecutiveMetrics::localMonth($at), 0, 4);
        $monthOf = fn (?CarbonInterface $at) => $at === null ? null : ExecutiveMetrics::localMonth($at);

        $received = self::receivedIn($rows, (string) $year, $yearOf);
        $resolved = self::resolvedIn($rows, (string) $year, $yearOf);

        $months = [];
        foreach (range(1, 12) as $m) {
            $key = sprintf('%04d-%02d', $year, $m);
            $stats = PeriodStats::of(
                self::receivedIn($received, $key, $monthOf),
                self::resolvedIn($resolved, $key, $monthOf),
                $now,
            );
            $months[] = ['month' => $key] + $stats;
        }

        return [
            'year' => $year,
            'summary' => [
                'current' => PeriodStats::of($received, $resolved, $now),
                'previous' => PeriodStats::of(
                    self::receivedIn($rows, (string) ($year - 1), $yearOf),
                    self::resolvedIn($rows, (string) ($year - 1), $yearOf),
                    $now,
                ),
            ],
            'months' => $months,
            'category_by_month' => self::categoryByMonth($received, $year, $names['category']),
            'opd' => self::byOpd($received, $resolved, $now, $names['opd']),
        ];
    }

    /** Diterima dalam periode, termasuk yang kemudian ditolak. */
    private static function receivedIn(Collection $rows, string $key, callable $period): Collection
    {
        return $rows->filter(fn (Report $r) => $period($r->received_at) === $key)->values();
    }

    /** Selesai dalam periode: berstatus `resolved` dan diverifikasi di periode itu. */
    private static function resolvedIn(Collection $rows, string $key, callable $period): Collection
    {
        return $rows
            ->filter(fn (Report $r) => $r->status === Report::STATUS_RESOLVED && $period($r->verified_at) === $key)
            ->values();
    }

    private static function daily(Collection $received, Collection $resolved, string $month): array
    {
        $in = $received->countBy(fn (Report $r) => ExecutiveMetrics::localDate($r->received_at));
        $done = $resolved->countBy(fn (Report $r) => ExecutiveMetrics::localDate($r->verified_at));

        $first = CarbonImmutable::createFromFormat('!Y-m', $month);
        $out = [];
        for ($d = 0; $d < $first->daysInMonth; $d++) {
            $date = $first->addDays($d)->format('Y-m-d');
            $out[] = [
                'date' => $date,
                'received' => (int) ($in[$date] ?? 0),
                'resolved' => (int) ($done[$date] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * Kepatuhan SLA bulan ini dalam empat kelompok.
     *
     * Yang selesai dinilai dari laporan yang selesai bulan ini; yang masih
     * terbuka dinilai dari laporan yang diterima bulan ini, keadaan saat ini.
     */
    private static function sla(Collection $received, Collection $resolved, CarbonInterface $now): array
    {
        $out = ['resolved_on_time' => 0, 'resolved_late' => 0, 'open_within_sla' => 0, 'open_late' => 0];

        foreach ($resolved as $r) {
            $late = ExecutiveMetrics::resolvedLate($r);
            if ($late !== null) {
                $out[$late ? 'resolved_late' : 'resolved_on_time']++;
            }
        }

        foreach ($received as $r) {
            if (ExecutiveMetrics::isOpen($r)) {
                $out[ExecutiveMetrics::lateKind($r, $now) === null ? 'open_within_sla' : 'open_late']++;
            }
        }

        return $out;
    }

    /**
     * Angka per PD. PD yang dipakai adalah PD laporan SAAT INI: laporan yang
     * dialihkan dihitung di PD tujuannya, dan jam SLA-nya memang tidak diulang
     * saat dialihkan.
     */
    private static function byOpd(Collection $received, Collection $resolved, CarbonInterface $now, array $opdNames): array
    {
        $key = fn (Report $r) => (string) ($r->opd_id ?? '');
        $recvBy = $received->groupBy($key);
        $doneBy = $resolved->groupBy($key);

        return $recvBy->keys()->merge($doneBy->keys())->unique()
            ->map(function (string $id) use ($recvBy, $doneBy, $now, $opdNames) {
                $opdId = $id === '' ? null : (int) $id;

                return [
                    'opd_id' => $opdId,
                    'name' => $opdId === null ? ExecutiveMetrics::UNASSIGNED_OPD : ($opdNames[$opdId] ?? null),
                ] + PeriodStats::of($recvBy->get($id, collect()), $doneBy->get($id, collect()), $now);
            })
            ->sortByDesc('received')
            ->values()
            ->all();
    }

    private static function categories(Collection $current, Collection $previous, array $names): array
    {
        $cur = $current->countBy('category_id');
        $prev = $previous->countBy('category_id');

        return $cur->keys()->merge($prev->keys())->unique()
            ->map(fn ($id) => [
                'category_id' => $id,
                'name' => $names[$id] ?? null,
                'current' => (int) ($cur[$id] ?? 0),
                'previous' => (int) ($prev[$id] ?? 0),
            ])
            ->sortByDesc('current')
            ->values()
            ->all();
    }

    private static function villages(Collection $received, array $names): array
    {
        return $received
            ->filter(fn (Report $r) => $r->village_id !== null)
            ->countBy('village_id')
            ->map(fn ($n, $id) => ['village_id' => (int) $id, 'name' => $names[$id] ?? null, 'total' => (int) $n])
            ->sortByDesc('total')
            ->values()
            ->all();
    }

    /** Jumlah laporan diterima per kategori, satu angka per bulan Januari sampai Desember. */
    private static function categoryByMonth(Collection $received, int $year, array $names): array
    {
        return $received
            ->groupBy('category_id')
            ->map(function (Collection $g, $id) use ($names) {
                $totals = array_fill(0, 12, 0);
                foreach ($g as $r) {
                    $totals[(int) substr(ExecutiveMetrics::localMonth($r->received_at), 5, 2) - 1]++;
                }

                return ['category_id' => $id, 'name' => $names[$id] ?? null, 'totals' => $totals];
            })
            ->sortByDesc(fn ($x) => array_sum($x['totals']))
            ->values()
            ->all();
    }
}
