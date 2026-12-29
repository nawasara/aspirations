<?php

namespace Nawasara\Aspirations\Services\Dashboard;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Nawasara\Aspirations\Models\Report;

/**
 * Halaman 1 dashboard eksekutif: tunggakan saat ini dan tren beberapa hari.
 *
 * Murni: menerima laporan yang sudah dimuat, tidak menyentuh basis data,
 * sehingga aturannya diuji tanpa basis data. Pemuatannya di ExecutiveDashboard.
 *
 * Angka tunggakan dan keterlambatan mencakup SEMUA laporan terbuka, tidak
 * dibatasi `days`. Laporan telat dari bulan lalu tetap telat hari ini.
 */
class OverviewReport
{
    public const OLDEST_LATE_LIMIT = 10;

    /**
     * @param  Collection<int, Report>  $open  semua laporan terbuka
     * @param  Collection<int, Report>  $recent  laporan yang diterima dalam jendela `days`
     * @param  array{opd: array<int,string>, category: array<string,string>, village: array<int,string>}  $names
     */
    public static function build(Collection $open, Collection $recent, CarbonInterface $now, int $days, array $names): array
    {
        $rows = $open->map(fn (Report $r) => [
            'report' => $r,
            'late' => ExecutiveMetrics::lateKind($r, $now),
            'days_late' => ExecutiveMetrics::daysLate($r, $now),
        ]);

        $late = $rows->filter(fn ($x) => $x['late'] !== null);

        return [
            'generated_at' => $now->copy()->setTimezone(ExecutiveMetrics::TIMEZONE)->toIso8601String(),
            'days' => $days,
            'summary' => [
                'unresolved' => $rows->count(),
                'late' => $late->count(),
                'late_by_kind' => self::byKind($late),
                'by_status' => self::byStatus($rows),
                'late_by_age' => self::byAge($late),
            ],
            'daily' => self::daily($recent, $now, $days),
            'category_trend' => self::categoryTrend($recent, $names['category']),
            'unresolved_by_opd' => self::grouped($rows, 'opd_id', $names['opd'], ExecutiveMetrics::UNASSIGNED_OPD),
            'unresolved_by_category' => self::grouped($rows, 'category_id', $names['category'], null),
            'oldest_late' => self::oldestLate($late, $now, $names),
        ];
    }

    /** @return array<string,int> */
    private static function byStatus(Collection $rows): array
    {
        $out = array_fill_keys(ExecutiveMetrics::OPEN_STATUSES, 0);
        foreach ($rows as $x) {
            $out[$x['report']->status]++;
        }

        return $out;
    }

    /** @return array<string,int> */
    private static function byAge(Collection $late): array
    {
        $out = ['d1_7' => 0, 'd8_30' => 0, 'over_30' => 0];
        foreach ($late as $x) {
            $out[ExecutiveMetrics::ageBucket($x['days_late'])]++;
        }

        return $out;
    }

    /** @return array<string,int> */
    private static function byKind(Collection $late): array
    {
        $out = [ExecutiveMetrics::LATE_RESPONSE => 0, ExecutiveMetrics::LATE_RESOLUTION => 0];
        foreach ($late as $x) {
            $out[$x['late']]++;
        }

        return $out;
    }

    /**
     * Satu baris per hari WIB, termasuk hari tanpa laporan, supaya grafik
     * tidak melompati hari kosong.
     */
    private static function daily(Collection $recent, CarbonInterface $now, int $days): array
    {
        $counts = $recent->countBy(fn (Report $r) => ExecutiveMetrics::localDate($r->received_at));
        $today = $now->copy()->setTimezone(ExecutiveMetrics::TIMEZONE)->startOfDay();

        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = $today->copy()->subDays($i)->format('Y-m-d');
            $out[] = ['date' => $d, 'received' => (int) ($counts[$d] ?? 0)];
        }

        return $out;
    }

    /** Hanya pasangan tanggal-kategori yang ada laporannya. */
    private static function categoryTrend(Collection $recent, array $categoryNames): array
    {
        return $recent
            ->groupBy(fn (Report $r) => ExecutiveMetrics::localDate($r->received_at).'|'.$r->category_id)
            ->map(function (Collection $g, string $key) use ($categoryNames) {
                [$date, $categoryId] = explode('|', $key, 2);

                return [
                    'date' => $date,
                    'category_id' => $categoryId,
                    'name' => $categoryNames[$categoryId] ?? null,
                    'total' => $g->count(),
                ];
            })
            ->sortBy([['date', 'asc'], ['total', 'desc']])
            ->values()
            ->all();
    }

    /**
     * Tunggakan per PD atau per kategori, urut tunggakan terbanyak.
     *
     * Laporan berstatus `submitted` yang belum punya PD dikumpulkan di baris
     * `opd_id: null`, tidak dibuang: itu tunggakan di meja admin kabupaten.
     */
    private static function grouped(Collection $rows, string $key, array $names, ?string $nullLabel): array
    {
        $idKey = $key === 'opd_id' ? 'opd_id' : 'category_id';

        return $rows
            ->groupBy(fn ($x) => (string) ($x['report']->{$key} ?? ''))
            ->map(function (Collection $g, string $id) use ($names, $nullLabel, $idKey) {
                $late = $g->filter(fn ($x) => $x['late'] !== null);
                $realId = $id === '' ? null : ($idKey === 'opd_id' ? (int) $id : $id);

                $row = [
                    $idKey => $realId,
                    'name' => $realId === null ? $nullLabel : ($names[$realId] ?? null),
                    'unresolved' => $g->count(),
                    'late' => $late->count(),
                    'max_days_late' => (int) $late->max('days_late'),
                    'late_by_kind' => self::byKind($late),
                    'by_status' => self::byStatus($g),
                    'late_by_age' => self::byAge($late),
                ];

                return $row;
            })
            ->sortByDesc('unresolved')
            ->values()
            ->all();
    }

    private static function oldestLate(Collection $late, CarbonInterface $now, array $names): array
    {
        return $late
            ->sortByDesc('days_late')
            ->take(self::OLDEST_LATE_LIMIT)
            ->map(function ($x) use ($now, $names) {
                /** @var Report $r */
                $r = $x['report'];
                $due = ExecutiveMetrics::missedDeadline($r, $now);

                return [
                    'code' => $r->code,
                    'opd_id' => $r->opd_id,
                    'opd_name' => $r->opd_id === null ? ExecutiveMetrics::UNASSIGNED_OPD : ($names['opd'][$r->opd_id] ?? null),
                    'category' => $names['category'][$r->category_id] ?? null,
                    'village' => $r->village_id === null ? null : ($names['village'][$r->village_id] ?? null),
                    'status' => $r->status,
                    'late_kind' => $x['late'],
                    'due_at' => $due?->copy()->setTimezone(ExecutiveMetrics::TIMEZONE)->toIso8601String(),
                    'days_late' => $x['days_late'],
                ];
            })
            ->values()
            ->all();
    }
}
