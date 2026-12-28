<?php

namespace Nawasara\Aspirations\Tests;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Schema;
use Nawasara\Aspirations\Models\Report;
use Nawasara\Aspirations\Models\Response;
use Nawasara\Aspirations\Services\ReportNotifier;
use Nawasara\Aspirations\Services\ReportWorkflow;
use Nawasara\Registry\Models\Opd;
use Nawasara\Registry\Support\MembershipResolver;
use Tests\TestCase;

/**
 * Pengalihan oleh ANGGOTA OPD benar-benar tersimpan (28 Des 2026).
 *
 * Penjaga tulis ScopedToOpd menolak anggota yang memindahkan `opd_id` ke OPD
 * lain, sehingga pengalihan gagal bagi semua admin OPD dan Kabid. RerouteTest
 * tidak menangkapnya karena berhenti sebelum penyimpanan.
 */
class RerouteWriteGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Koneksi sendiri di memori: jangan pernah menyentuh basis data asli,
        // apa pun isi .env atau cache konfigurasi.
        config([
            'database.connections.reroute_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'reroute_test',
            'activitylog.enabled' => false,
        ]);

        Schema::create('nawasara_registry_opd', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('nawasara_aspirations_reports', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('opd_id')->nullable();
            $t->string('status');
            $t->unsignedBigInteger('responded_by')->nullable();
            $t->unsignedBigInteger('verifier_id')->nullable();
            $t->timestamp('sla_due_at')->nullable();
            $t->timestamps();
        });
        Schema::create('nawasara_aspirations_responses', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('report_id');
            $t->unsignedBigInteger('user_id');
            $t->string('status_from');
            $t->string('status_to');
            $t->text('body');
            $t->boolean('is_internal');
            $t->timestamps();
        });

        Opd::query()->insert([['id' => 1, 'name' => 'Dinas Asal'], ['id' => 2, 'name' => 'Dinas Tujuan']]);

        // Pelaku adalah anggota OPD 1, bukan peran lintas OPD.
        $memberships = $this->createStub(MembershipResolver::class);
        $memberships->method('resolve')->willReturn(['state' => 'member', 'opdId' => 1]);
        $this->app->instance(MembershipResolver::class, $memberships);

        $this->actingAs((new User)->forceFill(['id' => 10]));
    }

    private function report(): Report
    {
        return Report::create([
            'opd_id' => 1,
            'status' => Report::STATUS_IN_PROGRESS,
            'responded_by' => 10,
            'verifier_id' => 11,
            'sla_due_at' => '2026-12-30 10:00:00',
        ]);
    }

    public function test_anggota_opd_dapat_mengalihkan_laporannya(): void
    {
        $notifier = $this->createMock(ReportNotifier::class);
        $notifier->expects($this->once())->method('rerouted');
        $this->app->instance(ReportNotifier::class, $notifier);

        $report = $this->report();
        app(ReportWorkflow::class)->reroute($report, auth()->user(), Opd::findOrFail(2), 'Salah dinas.');

        $saved = Report::withoutGlobalScopes()->findOrFail($report->id);
        $this->assertSame(2, (int) $saved->opd_id);
        $this->assertSame(Report::STATUS_DISPATCHED, $saved->status);
        $this->assertNull($saved->responded_by);
        $this->assertNull($saved->verifier_id);
        $this->assertSame('2026-12-30 10:00:00', $saved->sla_due_at->format('Y-m-d H:i:s'));
        $this->assertSame(2, Response::where('report_id', $report->id)->count());
        $this->assertNull(Report::find($report->id), 'Laporan tidak lagi terlihat oleh OPD asal.');

        $this->assertWriteGuardActive();
    }

    /** Pengecualian hanya untuk pengalihan; tulis biasa tetap dijaga. */
    private function assertWriteGuardActive(): void
    {
        $other = $this->report();
        $other->opd_id = 2;

        $this->expectException(AuthorizationException::class);
        $other->save();
    }
}
