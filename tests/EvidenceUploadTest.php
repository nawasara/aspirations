<?php

namespace Nawasara\Aspirations\Tests;

use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Nawasara\Aspirations\Http\Api\StaffReportController;
use Nawasara\Aspirations\Models\Report;
use Nawasara\Aspirations\Models\Response;
use Nawasara\Aspirations\Services\PhotoUploader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * BUG-010: foto bukti dan penyerahan ke Kabid dari panel GO.
 *
 * Tiga keputusan yang salahnya tidak menghasilkan 500, sehingga lolos tanpa
 * disadari: foto ditolak karena pengunggah belum menulis tanggapan, foto
 * diterima pada laporan yang sudah selesai, dan NIP pemeriksa dibuang
 * diam-diam oleh validasi `/submit`.
 */
class EvidenceUploadTest extends TestCase
{
    private function response(int $userId, bool $internal = false): Response
    {
        $r = new Response;
        $r->user_id = $userId;
        $r->is_internal = $internal;

        return $r;
    }

    public function test_jangkar_utama_tanggapan_terakhir_pengunggah(): void
    {
        $milikLain = $this->response(9);
        $milikSendiri = $this->response(5);

        // Urutan: terbaru dulu.
        $anchor = StaffReportController::evidenceAnchor([$milikLain, $milikSendiri], 5);

        $this->assertSame($milikSendiri, $anchor);
    }

    /** Foto yang menempel pada catatan internal tidak tampil di linimasa warga. */
    public function test_catatan_internal_sendiri_bukan_jangkar(): void
    {
        $catatanSendiri = $this->response(5, internal: true);
        $tanggapanSendiri = $this->response(5);

        $anchor = StaffReportController::evidenceAnchor([$catatanSendiri, $tanggapanSendiri], 5);

        $this->assertSame($tanggapanSendiri, $anchor);
    }

    /**
     * Laporan dimulai admin OPD, dikerjakan petugas. Dulu: 422
     * response_required, dan petugas tidak dapat menyerahkan laporannya.
     */
    public function test_tanpa_tanggapan_sendiri_jangkar_tanggapan_publik_terakhir(): void
    {
        $catatanInternal = $this->response(9, internal: true);
        $mulaiOlehAdmin = $this->response(9);

        $anchor = StaffReportController::evidenceAnchor([$catatanInternal, $mulaiOlehAdmin], 5);

        $this->assertSame($mulaiOlehAdmin, $anchor, 'Catatan internal tidak terlihat warga, jadi bukan tempat foto bukti.');
    }

    public function test_tanpa_tanggapan_sama_sekali_tetap_diterima_tanpa_jangkar(): void
    {
        $this->assertNull(StaffReportController::evidenceAnchor([], 5));
    }

    public function test_penyimpan_foto_menerima_tanpa_jangkar(): void
    {
        $param = (new \ReflectionMethod(PhotoUploader::class, 'storeEvidencePhoto'))->getParameters()[1];

        $this->assertSame('response', $param->getName());
        $this->assertTrue($param->allowsNull(), 'response_id nullable; jangkar yang kosong bukan alasan menolak foto.');
    }

    public function test_foto_bukti_diterima_saat_ditangani(): void
    {
        $this->assertTrue(StaffReportController::acceptsEvidence(Report::STATUS_IN_PROGRESS));
    }

    /** Foto yang ditambahkan setelah Kabid memeriksa tidak pernah ia lihat. */
    #[DataProvider('statusTanpaUnggah')]
    public function test_foto_bukti_ditolak_di_luar_penanganan(string $status): void
    {
        $this->assertFalse(StaffReportController::acceptsEvidence($status));
    }

    public static function statusTanpaUnggah(): array
    {
        return [
            'baru masuk' => [Report::STATUS_SUBMITTED],
            'diteruskan, belum dimulai' => [Report::STATUS_DISPATCHED],
            'menunggu pemeriksaan' => [Report::STATUS_AWAITING_VERIFICATION],
            'selesai' => [Report::STATUS_RESOLVED],
            'ditolak' => [Report::STATUS_REJECTED],
        ];
    }

    private function validateSubmit(array $data): \Illuminate\Validation\Validator
    {
        // Tanpa `exists:users,id`: aturan itu butuh basis data, dan yang diuji
        // di sini hanya pasangan verifier_id / verifier_nip.
        $rules = array_map(
            fn (array $r) => array_values(array_filter($r, fn ($rule) => ! str_starts_with((string) $rule, 'exists:'))),
            StaffReportController::submitRules(),
        );

        return (new Factory(new Translator(new ArrayLoader, 'id')))->make($data, $rules);
    }

    /** Panel GO memilih Kabid dari direktori SIMAS, yang hanya memberi NIP. */
    public function test_submit_menerima_nip_pemeriksa(): void
    {
        $this->assertFalse($this->validateSubmit(['verifier_nip' => '198501012010011001', 'body' => 'Selesai.'])->fails());
    }

    public function test_submit_tetap_menerima_id_pemeriksa(): void
    {
        $this->assertFalse($this->validateSubmit(['verifier_id' => 12, 'body' => 'Selesai.'])->fails());
    }

    /** Bila keduanya dikirim, ID yang dipakai; NIP yang cacat tidak menggagalkannya. */
    public function test_id_pemeriksa_menang_atas_nip(): void
    {
        $v = $this->validateSubmit(['verifier_id' => 12, 'verifier_nip' => 'bukan-nip', 'body' => 'Selesai.']);

        $this->assertFalse($v->fails());
        $this->assertArrayNotHasKey('verifier_nip', $v->validated());
    }

    public function test_submit_tanpa_pemeriksa_ditolak(): void
    {
        $v = $this->validateSubmit(['body' => 'Selesai.']);

        $this->assertTrue($v->fails());
        $this->assertArrayHasKey('verifier_id', $v->errors()->toArray());
    }

    #[DataProvider('nipTidakSah')]
    public function test_nip_harus_18_digit(string $nip): void
    {
        $this->assertTrue($this->validateSubmit(['verifier_nip' => $nip, 'body' => 'Selesai.'])->fails());
    }

    public static function nipTidakSah(): array
    {
        return [
            'terlalu pendek' => ['19850101'],
            'ada huruf' => ['19850101201001100A'],
            'pakai spasi' => ['198501012010 11001'],
            'wildcard LIKE' => ['%'],
        ];
    }
}
