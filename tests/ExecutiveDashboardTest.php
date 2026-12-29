<?php

namespace Nawasara\Aspirations\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Nawasara\Aspirations\Models\Report;
use Nawasara\Aspirations\Services\Dashboard\ExecutiveMetrics;
use Nawasara\Aspirations\Services\Dashboard\OverviewReport;
use Nawasara\Aspirations\Services\Dashboard\PeriodReport;
use Nawasara\Aspirations\Services\Dashboard\PeriodStats;
use PHPUnit\Framework\TestCase;

/**
 * Dashboard eksekutif (29 Des 2026), diuji tanpa basis data.
 *
 * Yang dikunci di sini adalah keputusan yang mudah dibatalkan tanpa sadar:
 * jam SLA berhenti saat penyelesaian dikirim (bukan saat diverifikasi), hari
 * dihitung dalam WIB, laporan ditolak tidak ikut penyebut, dan laporan tanpa
 * PD tetap muncul.
 */
class ExecutiveDashboardTest extends TestCase
{
    private const NAMES = [
        'opd' => [14 => 'Dinas PUPR'],
        'category' => ['cat-a' => 'Jalan', 'cat-b' => 'Sosial'],
        'village' => [251 => 'Tonatan'],
    ];

    protected function setUp(): void
    {
        date_default_timezone_set('UTC');
    }

    /** Waktu UTC, seperti yang tersimpan di basis data. */
    private function at(?string $utc): ?Carbon
    {
        return $utc === null ? null : Carbon::parse($utc, 'UTC');
    }

    private function report(array $attrs): Report
    {
        $dates = ['received_at', 'first_responded_at', 'response_due_at', 'resolution_submitted_at', 'sla_due_at', 'verified_at'];
        foreach ($dates as $col) {
            if (array_key_exists($col, $attrs)) {
                $attrs[$col] = $this->at($attrs[$col]);
            }
        }

        $report = new Report;
        $report->setRawAttributes(array_merge([
            'code' => 'LB-X',
            'status' => Report::STATUS_DISPATCHED,
            'opd_id' => 14,
            'category_id' => 'cat-a',
            'village_id' => null,
            'rating' => null,
            'received_at' => $this->at('2026-12-01 01:00'),
            'first_responded_at' => null,
            'response_due_at' => null,
            'resolution_submitted_at' => null,
            'sla_due_at' => null,
            'verified_at' => null,
        ], $attrs));

        return $report;
    }

    private function now(string $utc = '2026-12-28 12:00'): CarbonImmutable
    {
        return CarbonImmutable::parse($utc, 'UTC');
    }

    public function test_open_report_past_resolution_deadline_is_late_by_resolution(): void
    {
        $r = $this->report(['first_responded_at' => '2026-12-01 02:00', 'sla_due_at' => '2026-12-20 12:00']);

        $this->assertSame(ExecutiveMetrics::LATE_RESOLUTION, ExecutiveMetrics::lateKind($r, $this->now()));
        $this->assertSame(8, ExecutiveMetrics::daysLate($r, $this->now()));
    }

    public function test_unanswered_report_past_response_deadline_is_late_by_response(): void
    {
        $r = $this->report(['response_due_at' => '2026-12-28 11:00', 'sla_due_at' => '2027-01-10 00:00']);

        $this->assertSame(ExecutiveMetrics::LATE_RESPONSE, ExecutiveMetrics::lateKind($r, $this->now()));
        // Satu jam lewat sudah dihitung satu hari: dibulatkan ke atas.
        $this->assertSame(1, ExecutiveMetrics::daysLate($r, $this->now()));
    }

    public function test_awaiting_verification_is_not_late_when_work_was_submitted_in_time(): void
    {
        // OPD mengirim penyelesaian sebelum tenggat, Kabid belum memeriksa.
        // Antrean pemeriksaan bukan keterlambatan OPD.
        $r = $this->report([
            'status' => Report::STATUS_AWAITING_VERIFICATION,
            'first_responded_at' => '2026-12-01 02:00',
            'resolution_submitted_at' => '2026-12-10 00:00',
            'sla_due_at' => '2026-12-15 00:00',
        ]);

        $this->assertNull(ExecutiveMetrics::lateKind($r, $this->now()));
    }

    public function test_closed_reports_are_never_late_now(): void
    {
        foreach ([Report::STATUS_RESOLVED, Report::STATUS_REJECTED] as $status) {
            $r = $this->report(['status' => $status, 'sla_due_at' => '2026-12-02 00:00']);
            $this->assertNull(ExecutiveMetrics::lateKind($r, $this->now()), $status);
        }
    }

    public function test_resolution_timing_stops_at_submission_not_verification(): void
    {
        $r = $this->report([
            'status' => Report::STATUS_RESOLVED,
            'received_at' => '2026-12-01 00:00',
            'resolution_submitted_at' => '2026-12-03 00:00',
            'sla_due_at' => '2026-12-04 00:00',
            'verified_at' => '2026-12-09 00:00',
        ]);

        $this->assertFalse(ExecutiveMetrics::resolvedLate($r));
        $this->assertSame(48.0, ExecutiveMetrics::resolutionHours($r));
        $this->assertSame(144.0, ExecutiveMetrics::verificationHours($r));
    }

    public function test_period_stats_exclude_rejected_from_resolution_rate(): void
    {
        $received = [
            $this->report(['status' => Report::STATUS_RESOLVED]),
            $this->report(['status' => Report::STATUS_DISPATCHED]),
            $this->report(['status' => Report::STATUS_REJECTED]),
            $this->report(['status' => Report::STATUS_REJECTED]),
        ];

        $stats = PeriodStats::of($received, [], $this->now());

        $this->assertSame(4, $stats['received']);
        $this->assertSame(2, $stats['rejected']);
        $this->assertSame(50, $stats['resolution_rate']);
        $this->assertNull($stats['on_time_pct'], 'tanpa laporan selesai, null bukan 0');
        $this->assertNull($stats['rating']);
    }

    public function test_never_answered_report_counts_as_late_response(): void
    {
        $stats = PeriodStats::of([
            $this->report(['response_due_at' => '2026-12-02 00:00']),
            $this->report(['response_due_at' => '2026-12-02 00:00', 'first_responded_at' => '2026-12-01 03:00']),
        ], [], $this->now());

        $this->assertSame(1, $stats['late_response']);
        // Rata-rata hanya dari yang direspons; yang diam tertangkap di late_response.
        $this->assertSame(2.0, $stats['avg_response_hours']);
    }

    public function test_overview_buckets_days_in_wib_and_keeps_unassigned_reports(): void
    {
        $now = $this->now('2026-12-28 12:00');

        // 27 Des 18:00 UTC = 28 Des 01:00 WIB.
        $lateNight = $this->report(['code' => 'LB-A', 'received_at' => '2026-12-27 18:00']);
        $unassigned = $this->report([
            'code' => 'LB-B',
            'status' => Report::STATUS_SUBMITTED,
            'opd_id' => null,
            'received_at' => '2026-12-27 10:00',
            'sla_due_at' => '2026-12-01 00:00',
        ]);

        $out = OverviewReport::build(collect([$lateNight, $unassigned]), collect([$lateNight, $unassigned]), $now, 3, self::NAMES);

        $this->assertSame([
            ['date' => '2026-12-26', 'received' => 0],
            ['date' => '2026-12-27', 'received' => 1],
            ['date' => '2026-12-28', 'received' => 1],
        ], $out['daily']);

        $this->assertSame(2, $out['summary']['unresolved']);
        $this->assertSame(1, $out['summary']['by_status'][Report::STATUS_SUBMITTED]);
        $this->assertSame(['d1_7' => 0, 'd8_30' => 1, 'over_30' => 0], $out['summary']['late_by_age']);

        $byOpd = collect($out['unresolved_by_opd'])->keyBy(fn ($r) => (string) $r['opd_id']);
        $this->assertSame(ExecutiveMetrics::UNASSIGNED_OPD, $byOpd['']['name']);
        $this->assertSame('Dinas PUPR', $byOpd['14']['name']);

        $this->assertSame('LB-B', $out['oldest_late'][0]['code']);
        $this->assertSame(28, $out['oldest_late'][0]['days_late']);
        $this->assertSame('2026-12-01T07:00:00+07:00', $out['oldest_late'][0]['due_at']);
    }

    public function test_monthly_separates_received_month_from_resolved_month(): void
    {
        // Diterima November, selesai Desember: masuk angka diterima November
        // dan angka selesai Desember, bukan dua-duanya di satu bulan.
        $carried = $this->report([
            'status' => Report::STATUS_RESOLVED,
            'received_at' => '2026-11-20 00:00',
            'resolution_submitted_at' => '2026-12-02 00:00',
            'sla_due_at' => '2026-12-01 00:00',
            'verified_at' => '2026-12-03 00:00',
            'rating' => 4,
        ]);
        $fresh = $this->report([
            'received_at' => '2026-12-05 00:00',
            'village_id' => 251,
            'sla_due_at' => '2026-12-10 00:00',
        ]);

        $out = PeriodReport::monthly(collect([$carried, $fresh]), '2026-12', $this->now(), self::NAMES);

        $this->assertSame(1, $out['summary']['current']['received']);
        $this->assertSame(1, $out['summary']['current']['resolved']);
        $this->assertSame(1, $out['summary']['previous']['received']);
        $this->assertSame(0, $out['summary']['previous']['resolved']);
        $this->assertSame(4.0, $out['summary']['current']['rating']);

        $this->assertCount(31, $out['daily']);
        $this->assertSame(
            ['resolved_on_time' => 0, 'resolved_late' => 1, 'open_within_sla' => 0, 'open_late' => 1],
            $out['sla'],
        );
        $this->assertSame([['village_id' => 251, 'name' => 'Tonatan', 'total' => 1]], $out['villages']);
    }

    public function test_yearly_has_twelve_months_and_category_totals(): void
    {
        $rows = collect([
            $this->report(['category_id' => 'cat-b', 'received_at' => '2026-01-10 00:00']),
            $this->report(['category_id' => 'cat-b', 'received_at' => '2026-12-31 18:00']), // 1 Jan 2027 WIB
            $this->report(['category_id' => 'cat-b', 'received_at' => '2025-12-31 18:00']), // 1 Jan 2026 WIB
        ]);

        $out = PeriodReport::yearly($rows, 2026, $this->now(), self::NAMES);

        $this->assertCount(12, $out['months']);
        $this->assertSame(2, $out['summary']['current']['received']);
        $this->assertSame([2, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0], $out['category_by_month'][0]['totals']);
        $this->assertSame('Sosial', $out['category_by_month'][0]['name']);
    }
}
