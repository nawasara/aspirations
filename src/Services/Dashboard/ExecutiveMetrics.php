<?php

namespace Nawasara\Aspirations\Services\Dashboard;

use Carbon\CarbonInterface;
use Nawasara\Aspirations\Models\Report;

/**
 * Aturan per laporan untuk dashboard eksekutif.
 *
 * Satu tempat untuk pertanyaan "terlambatkah laporan ini" dan "berapa lama
 * dikerjakan", supaya tiga endpoint dashboard tidak masing-masing menulis
 * rumusnya sendiri.
 *
 * ## Jam SLA berhenti di `resolution_submitted_at`, bukan `verified_at`
 *
 * Tenggat penyelesaian adalah janji OPD. Begitu OPD mengirim penyelesaian,
 * jamnya berhenti; antrean pemeriksaan Kabid punya tenggatnya sendiri
 * (`verification_due_at`). Memakai `verified_at` membuat OPD yang selesai
 * tepat waktu tercatat terlambat karena pemeriksanya lambat. Aturan ini sama
 * dengan Report::scopeOverdue() dan isResolutionOverdue().
 *
 * ## Dua jenis terlambat
 *
 * Laporan terbuka terlambat bila belum direspons melewati `response_due_at`
 * ATAU belum dikirim penyelesaiannya melewati `sla_due_at`, sama persis dengan
 * scopeOverdue(). Bila keduanya lewat, yang dilaporkan adalah penyelesaian:
 * itu yang lebih berat dan tenggatnya yang dipakai menghitung hari terlambat.
 */
class ExecutiveMetrics
{
    public const TIMEZONE = 'Asia/Jakarta';

    public const LATE_RESPONSE = 'response';

    public const LATE_RESOLUTION = 'resolution';

    /**
     * Nama baris untuk laporan `submitted` yang belum punya PD: ditandai
     * saringan, atau kategorinya belum dipetakan ke PD. Jamnya tetap berjalan.
     */
    public const UNASSIGNED_OPD = 'Belum diteruskan ke PD';

    /** Status terbuka, urut sesuai alur, untuk rincian `by_status`. */
    public const OPEN_STATUSES = Report::OPEN_STATUSES;

    public static function isOpen(Report $r): bool
    {
        return in_array($r->status, Report::OPEN_STATUSES, true);
    }

    /**
     * Jenis keterlambatan laporan TERBUKA saat ini, atau null bila tidak telat.
     */
    public static function lateKind(Report $r, CarbonInterface $now): ?string
    {
        if (! self::isOpen($r)) {
            return null;
        }

        if ($r->resolution_submitted_at === null && $r->sla_due_at !== null && $now->greaterThan($r->sla_due_at)) {
            return self::LATE_RESOLUTION;
        }

        if ($r->first_responded_at === null && $r->response_due_at !== null && $now->greaterThan($r->response_due_at)) {
            return self::LATE_RESPONSE;
        }

        return null;
    }

    /** Tenggat yang dilewati, sesuai jenis keterlambatannya. */
    public static function missedDeadline(Report $r, CarbonInterface $now): ?CarbonInterface
    {
        return match (self::lateKind($r, $now)) {
            self::LATE_RESOLUTION => $r->sla_due_at,
            self::LATE_RESPONSE => $r->response_due_at,
            default => null,
        };
    }

    /**
     * Hari terlambat, dibulatkan ke atas: telat satu jam sudah "1 hari".
     * Nol bila tidak terlambat.
     */
    public static function daysLate(Report $r, CarbonInterface $now): int
    {
        $due = self::missedDeadline($r, $now);

        return $due === null ? 0 : (int) ceil($due->diffInSeconds($now, true) / 86400);
    }

    /** Kelompok umur keterlambatan untuk grafik. */
    public static function ageBucket(int $daysLate): string
    {
        return match (true) {
            $daysLate <= 7 => 'd1_7',
            $daysLate <= 30 => 'd8_30',
            default => 'over_30',
        };
    }

    /**
     * Saat OPD menyelesaikan laporan. Laporan lama yang tak punya
     * `resolution_submitted_at` jatuh ke `verified_at` supaya tetap terhitung.
     */
    public static function finishedAt(Report $r): ?CarbonInterface
    {
        return $r->resolution_submitted_at ?? $r->verified_at;
    }

    /**
     * Laporan selesai yang penyelesaiannya dikirim setelah tenggat.
     * Null bila tidak dapat dinilai (bukan selesai, atau tanpa tenggat).
     */
    public static function resolvedLate(Report $r): ?bool
    {
        $finished = self::finishedAt($r);

        if ($r->status !== Report::STATUS_RESOLVED || $finished === null || $r->sla_due_at === null) {
            return null;
        }

        return $finished->greaterThan($r->sla_due_at);
    }

    /**
     * Respons terlambat: direspons setelah tenggat, atau belum direspons dan
     * tenggatnya sudah lewat.
     *
     * Ini yang ditambahkan ke rata-rata waktu respons. Rata-rata saja hanya
     * melihat laporan yang SUDAH direspons, sehingga OPD yang tidak pernah
     * merespons justru tampak cepat.
     */
    public static function responseLate(Report $r, CarbonInterface $now): bool
    {
        if ($r->response_due_at === null) {
            return false;
        }

        $responded = $r->first_responded_at;

        return $responded !== null
            ? $responded->greaterThan($r->response_due_at)
            : $now->greaterThan($r->response_due_at);
    }

    public static function responseHours(Report $r): ?float
    {
        return self::hoursBetween($r->received_at, $r->first_responded_at);
    }

    /** Dari laporan diterima sampai OPD mengirim penyelesaian. */
    public static function resolutionHours(Report $r): ?float
    {
        return $r->status === Report::STATUS_RESOLVED
            ? self::hoursBetween($r->received_at, self::finishedAt($r))
            : null;
    }

    /** Lama Kabid memeriksa penyelesaian. Terpisah dari kinerja OPD. */
    public static function verificationHours(Report $r): ?float
    {
        return $r->status === Report::STATUS_RESOLVED
            ? self::hoursBetween($r->resolution_submitted_at, $r->verified_at)
            : null;
    }

    /** Tanggal kalender WIB. Server berjalan dalam UTC. */
    public static function localDate(CarbonInterface $at): string
    {
        return $at->copy()->setTimezone(self::TIMEZONE)->format('Y-m-d');
    }

    public static function localMonth(CarbonInterface $at): string
    {
        return $at->copy()->setTimezone(self::TIMEZONE)->format('Y-m');
    }

    private static function hoursBetween(?CarbonInterface $from, ?CarbonInterface $to): ?float
    {
        if ($from === null || $to === null) {
            return null;
        }

        return max(0.0, $from->diffInSeconds($to, false) / 3600);
    }
}
