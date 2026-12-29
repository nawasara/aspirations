<?php

namespace Nawasara\Aspirations\Services\Dashboard;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Nawasara\Aspirations\Models\Report;

/**
 * Pemuat data dashboard eksekutif: query di sini, hitungan di OverviewReport
 * dan PeriodReport.
 *
 * ## Kenapa dihitung di PHP, bukan GROUP BY
 *
 * Hari, bulan, dan tahun dihitung dalam WIB, sedangkan server dan kolom
 * waktunya UTC. Mengelompokkan di SQL berarti CONVERT_TZ, yang menuntut tabel
 * zona waktu MySQL terisi dan membuat aturannya tak bisa diuji tanpa MySQL.
 * Volumenya ribuan laporan per tahun dan hanya 13 kolom yang diambil, jadi
 * memuat lalu menghitung di PHP murah. Bila suatu saat ratusan ribu per tahun,
 * pindahkan agregasinya ke SQL atau tabel ringkasan.
 *
 * ## Isolasi per-OPD
 *
 * Tidak ada where-clause OPD di sini: global scope ScopedToOpd pada Report
 * yang mengerjakannya, sama seperti DashboardSummary. Pimpinan dan peran
 * lintas-OPD melihat semua PD, petugas OPD hanya PD-nya sendiri.
 */
class ExecutiveDashboard
{
    private const COLUMNS = [
        'id', 'code', 'status', 'opd_id', 'category_id', 'village_id', 'rating',
        'received_at', 'first_responded_at', 'response_due_at',
        'resolution_submitted_at', 'sla_due_at', 'verified_at',
    ];

    public function overview(int $days, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $since = $now->setTimezone(ExecutiveMetrics::TIMEZONE)->startOfDay()->subDays($days - 1)->utc();

        $open = Report::query()->select(self::COLUMNS)
            ->whereIn('status', Report::OPEN_STATUSES)
            ->get();

        $recent = Report::query()->select(self::COLUMNS)
            ->where('received_at', '>=', $since)
            ->get();

        return OverviewReport::build($open, $recent, $now, $days, $this->names($open->concat($recent)));
    }

    /** @param  string  $month  `YYYY-MM` */
    public function monthly(string $month, ?CarbonImmutable $now = null): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m', $month, ExecutiveMetrics::TIMEZONE);
        $rows = $this->touching($start->subMonth(), $start->addMonth());

        return PeriodReport::monthly($rows, $month, $now ?? CarbonImmutable::now(), $this->names($rows));
    }

    public function yearly(int $year, ?CarbonImmutable $now = null): array
    {
        $start = CarbonImmutable::create($year, 1, 1, 0, 0, 0, ExecutiveMetrics::TIMEZONE);
        $rows = $this->touching($start->subYear(), $start->addYear());

        return PeriodReport::yearly($rows, $year, $now ?? CarbonImmutable::now(), $this->names($rows));
    }

    /**
     * Laporan yang diterima ATAU diverifikasi dalam [from, until). Batasnya
     * waktu WIB yang diubah ke UTC sebelum dibandingkan.
     */
    private function touching(CarbonImmutable $from, CarbonImmutable $until): Collection
    {
        $from = $from->utc();
        $until = $until->utc();

        return Report::query()->select(self::COLUMNS)
            ->where(fn ($q) => $q
                ->where(fn ($x) => $x->where('received_at', '>=', $from)->where('received_at', '<', $until))
                ->orWhere(fn ($x) => $x->where('verified_at', '>=', $from)->where('verified_at', '<', $until)))
            ->get();
    }

    /**
     * Nama PD, kategori, dan desa untuk laporan yang dimuat. Satu query per
     * tabel, bukan per baris.
     *
     * @return array{opd: array<int,string>, category: array<string,string>, village: array<int,string>}
     */
    private function names(Collection $rows): array
    {
        $ids = fn (string $col) => $rows->pluck($col)->filter()->unique()->values()->all();

        return [
            'opd' => DB::table('nawasara_registry_opd')->whereIn('id', $ids('opd_id'))->pluck('name', 'id')->all(),
            'category' => DB::table('nawasara_aspirations_categories')->whereIn('id', $ids('category_id'))->pluck('name', 'id')->all(),
            'village' => DB::table('nawasara_aspirations_villages')->whereIn('id', $ids('village_id'))->pluck('name', 'id')->all(),
        ];
    }
}
