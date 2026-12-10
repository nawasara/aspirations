<?php

namespace Nawasara\Aspirations\Http\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Nawasara\Aspirations\Exceptions\SubmissionException;
use Nawasara\Aspirations\Exceptions\WorkflowException;
use Nawasara\Aspirations\Http\Resources\StaffReportResource;
use Nawasara\Aspirations\Models\Report;
use Nawasara\Aspirations\Models\Response;
use Nawasara\Aspirations\Services\PhotoUploader;
use Nawasara\Aspirations\Services\ReportWorkflow;

/**
 * Endpoint laporan untuk PANEL STAF (Next.js).
 *
 * Di belakang `api.staff` (JWT realm pegawai), yang sudah memetakan token ke
 * baris `users` dan menyalakan Auth::setUser(). Karena itu `ScopedToOpd` pada
 * model bekerja di sini persis seperti di panel Livewire — Admin OPD hanya
 * melihat laporan miliknya tanpa satu pun where-clause di controller ini.
 *
 * ⚠️ Menyembunyikan tombol di panel BUKAN penegakan. Setiap aksi di bawah
 * memeriksa izinnya sendiri, karena permintaan dapat dikirim langsung ke API
 * tanpa melewati antarmuka mana pun.
 */
class StaffReportController extends Controller
{
    public function __construct(
        protected ReportWorkflow $workflow,
        protected PhotoUploader $photos,
    ) {}

    /**
     * Antrean laporan.
     *
     * Tidak ada `where('opd_id', …)` di sini — global scope yang mengerjakannya.
     * Menuliskannya lagi di controller justru berbahaya: memberi kesan
     * penyaringan ada di sini, sehingga endpoint berikutnya yang lupa
     * menuliskannya terlihat wajar.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('aspirations.report.view');

        $data = $request->validate([
            'status' => ['nullable', 'string'],
            'overdue' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $reports = Report::query()
            ->with(['category', 'opd', 'responder', 'verifier'])
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['overdue'] ?? null, fn ($q) => $q->overdue())
            ->when($data['q'] ?? null, fn ($q, $search) => $q->where(function ($x) use ($search) {
                $x->where('code', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%");
            }))
            // Tenggat terdekat di atas: yang paling genting terlihat lebih dulu,
            // tanpa petugas harus memilih urutan.
            ->orderByRaw('sla_due_at IS NULL, sla_due_at ASC')
            ->paginate(25);

        return StaffReportResource::collection($reports)->response();
    }

    /**
     * Antrean verifikasi milik Kabid yang sedang masuk.
     *
     * Difilter pada `verifier_id`, bukan hanya status — Kabid hanya melihat
     * yang DITUJUKAN kepadanya (D1b), bukan seluruh laporan OPD yang menunggu
     * verifikasi.
     */
    public function verificationQueue(Request $request): JsonResponse
    {
        $this->authorize('aspirations.report.verify');

        $reports = Report::query()
            ->awaitingVerificationBy((int) $request->user()->getAuthIdentifier())
            ->with(['category', 'opd', 'responder', 'attachments'])
            ->orderBy('verification_due_at')
            ->paginate(25);

        return StaffReportResource::collection($reports)->response();
    }

    public function show(Request $request, string $code): JsonResponse
    {
        $this->authorize('aspirations.report.view');

        $report = Report::query()
            ->where('code', $code)
            ->with(['category', 'opd', 'responder', 'verifier', 'attachments',
                'responses' => fn ($q) => $q->with('user')])
            ->first();

        // Global scope sudah menyaring OPD lain, jadi laporan milik dinas lain
        // sampai di sini sebagai "tidak ada" — bukan sebagai 403. Itu memang
        // yang diinginkan: keberadaannya pun bukan urusan mereka.
        if (! $report) {
            return $this->notFound();
        }

        return (new StaffReportResource($report))->response();
    }

    /**
     * Catatan internal antar-petugas. Tidak mengubah status, tidak terlihat
     * warga, tidak mengirim notifikasi — lihat ReportWorkflow::addInternalNote.
     */
    public function addNote(Request $request, string $code): JsonResponse
    {
        $this->authorize('aspirations.report.respond');

        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);

        return $this->run($code, fn (Report $r) => $this->workflow
            ->addInternalNote($r, $request->user(), $data['body']));
    }

    /**
     * Alihkan laporan ke OPD lain — lihat ReportWorkflow::reroute.
     *
     * Setelah berhasil, laporan biasanya tidak lagi terlihat oleh pengalihnya
     * (sudah milik OPD lain). Jawaban tetap memuat laporan yang baru dialihkan,
     * supaya panel dapat menampilkan konfirmasi sebelum kembali ke daftar.
     */
    public function reroute(Request $request, string $code): JsonResponse
    {
        $this->authorize('aspirations.report.reassign');

        $data = $request->validate([
            'opd_id' => ['required', 'integer', 'exists:nawasara_registry_opd,id'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $target = \Nawasara\Registry\Models\Opd::findOrFail($data['opd_id']);

        return $this->run($code, fn (Report $r) => $this->workflow
            ->reroute($r, $request->user(), $target, $data['reason']));
    }

    /**
     * Daftar OPD tujuan pengalihan.
     *
     * Endpoint registry `/opd` memakai token aplikasi, bukan token staf
     * Keycloak yang dibawa panel, jadi daftar ini disediakan di jalur staf.
     *
     * @deprecated 30 November 2026: pakai `GET /staff/registry/opds`, yang
     *   terbuka bagi semua pegawai. Dipertahankan sampai panel GO pindah,
     *   lalu dihapus.
     */
    public function opds(Request $request): JsonResponse
    {
        $this->authorize('aspirations.report.reassign');

        $opds = \Nawasara\Registry\Models\Opd::query()
            ->orderBy('name')
            ->get(['id', 'code', 'name'])
            ->map(fn ($o) => ['id' => $o->id, 'code' => $o->code, 'name' => $o->name]);

        return response()->json(['data' => $opds]);
    }

    /** Staf mulai mengerjakan — mengisi first_responded_at (response time). */
    public function startWork(Request $request, string $code): JsonResponse
    {
        $this->authorize('aspirations.report.respond');

        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);

        return $this->run($code, fn (Report $r) => $this->workflow
            ->startWork($r, $request->user(), $data['body']));
    }

    /**
     * Staf menyerahkan pekerjaan ke Kabid pilihannya (D1b).
     *
     * `verifier_id` datang dari panel karena petugaslah yang tahu siapa
     * atasannya — tetapi siapa yang BOLEH ditunjuk tetap diputuskan server
     * (#16, #25, #26), bukan oleh daftar yang ditampilkan panel.
     */
    public function submitForVerification(Request $request, string $code): JsonResponse
    {
        $this->authorize('aspirations.report.respond');

        $data = $request->validate(self::submitRules());

        // Pemeriksa dicari DI DALAM run(), sesudah laporannya ditemukan: kode
        // laporan yang salah atau milik OPD lain tetap dijawab 404, dan endpoint
        // ini tidak dapat dipakai menanyakan NIP mana yang punya akun.
        return $this->run($code, function (Report $r) use ($request, $data) {
            $model = config('auth.providers.users.model');

            // Username realm pegawai ADALAH NIP (lihat StaffMeController::nipFrom),
            // jadi NIP dari direktori SIMAS cukup untuk menemukan akunnya.
            $verifier = isset($data['verifier_id'])
                ? $model::find($data['verifier_id'])
                : $model::where('username', $data['verifier_nip'])->first();

            // Pegawai SIMAS yang belum pernah masuk Nawasara tidak punya baris
            // `users`, dan karenanya juga belum dapat memegang peran Kabid.
            if (! $verifier) {
                throw new WorkflowException(
                    'Pegawai ini belum terdaftar sebagai pemeriksa di Nawasara. Minta admin OPD menunjuknya sebagai Kabid, atau pilih pemeriksa lain.'
                );
            }

            return $this->workflow->submitForVerification($r, $request->user(), $verifier, $data['body']);
        });
    }

    /**
     * Aturan penyerahan ke Kabid.
     *
     * Pemeriksa boleh ditunjuk lewat `verifier_id` (users.id) atau
     * `verifier_nip`. Panel GO memilih Kabid dari direktori SIMAS, yang hanya
     * memberi NIP; sebelum aturan ini, NIP itu dibuang Laravel tanpa galat dan
     * panel menebak ID-nya lewat pencarian nama. Bila keduanya dikirim,
     * `verifier_id` yang dipakai.
     *
     * NIP wajib tepat 18 digit: ia dicocokkan persis, dan aturan ini menutup
     * jalan bagi `%` atau nilai parsial.
     *
     * Dipisah supaya dapat diuji tanpa basis data.
     *
     * @return array<string, array<int, string>>
     */
    public static function submitRules(): array
    {
        return [
            'verifier_id' => ['required_without:verifier_nip', 'nullable', 'integer', 'exists:users,id'],
            // `exclude_with`: bila verifier_id ada, NIP diabaikan sepenuhnya,
            // termasuk validasinya; NIP yang cacat tidak boleh menggagalkan ID
            // yang sah.
            'verifier_nip' => ['exclude_with:verifier_id', 'nullable', 'string', 'regex:/^\d{18}\z/'],
            'body' => ['required', 'string', 'max:2000'],
        ];
    }

    /** Kabid menyetujui — laporan selesai. */
    public function approve(Request $request, string $code): JsonResponse
    {
        // Izin & aturan #16/#3 diperiksa di dalam workflow, pada
        // PERPINDAHANNYA — bukan di sini. Memeriksanya dua kali di dua tempat
        // yang berbeda adalah cara aturan lambat laun berbeda isinya.
        return $this->run($code, fn (Report $r) => $this->workflow
            ->approve($r, $request->user()));
    }

    /** Kabid mengembalikan pekerjaan ke staf, dengan alasan. */
    public function rejectWork(Request $request, string $code): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        return $this->run($code, fn (Report $r) => $this->workflow
            ->rejectWork($r, $request->user(), $data['reason']));
    }

    /**
     * Unggah foto bukti penanganan.
     *
     * Sumber BEBAS — kamera atau galeri (D2). Petugas bisa memotret saat sinyal
     * mati lalu mengunggah dari kantor; memaksa kamera aplikasi akan menghukum
     * petugas yang bekerja jujur di daerah bersinyal buruk. Penandanya dicatat
     * untuk mata Kabid, bukan untuk memblokir.
     */
    public function uploadEvidence(Request $request, string $code): JsonResponse
    {
        $this->authorize('aspirations.report.respond');

        $data = $request->validate(self::evidenceRules(), self::evidenceMessages());

        $report = Report::where('code', $code)->first();

        if (! $report) {
            return $this->notFound();
        }

        // Kabid memeriksa foto saat laporan diserahkan. Foto yang ditambahkan
        // sesudahnya, termasuk setelah laporan disetujui, tidak pernah ia lihat.
        if (! self::acceptsEvidence((string) $report->status)) {
            return response()->json([
                'error' => [
                    'code' => 'evidence_closed',
                    'message' => 'Foto bukti hanya dapat diunggah selama laporan sedang ditangani.',
                ],
            ], 422);
        }

        // BUG-010: dulu jangkarnya HARUS tanggapan pengunggah sendiri, dan
        // laporan yang dimulai orang lain (mis. admin OPD) ditolak 422
        // `response_required`. Jangkar hanya menentukan letak foto di linimasa;
        // kolomnya nullable, jadi ketiadaan jangkar bukan alasan menolak foto.
        $response = self::evidenceAnchor(
            Response::where('report_id', $report->id)->public()->latest('id')->get(),
            (int) $request->user()->getAuthIdentifier(),
        );

        try {
            $this->photos->storeEvidencePhoto(
                $report,
                $response,
                $request->file('photo'),
                $data['source'] ?? 'unknown',
                $data['caption'] ?? null,
            );
        } catch (SubmissionException $e) {
            return response()->json([
                'error' => ['code' => 'upload_rejected', 'message' => $e->getMessage()],
            ], 422);
        }

        $report->load(['category', 'opd', 'attachments']);

        return (new StaffReportResource($report))->response();
    }

    /**
     * Bolehkah foto bukti diunggah pada laporan berstatus ini?
     *
     * Hanya selama ditangani: itulah satu-satunya status yang dapat diserahkan
     * ke Kabid. Laporan yang dikembalikan Kabid kembali ke `in_progress`,
     * sehingga petugas tetap dapat menambah foto setelah ditolak.
     */
    public static function acceptsEvidence(string $status): bool
    {
        return $status === Report::STATUS_IN_PROGRESS;
    }

    /**
     * Tanggapan tempat foto bukti ditempelkan.
     *
     * Urutannya: tanggapan publik terakhir pengunggah, lalu tanggapan publik
     * terakhir siapa pun, lalu tidak ada (null). Catatan internal dilewati,
     * karena foto yang menempel di sana tidak tampil di linimasa warga.
     *
     * @param  iterable<Response>  $latestFirst  tanggapan laporan, terbaru dulu
     */
    public static function evidenceAnchor(iterable $latestFirst, int $actorId): ?Response
    {
        $fallback = null;

        foreach ($latestFirst as $response) {
            if ($response->is_internal) {
                continue;
            }

            if ((int) $response->user_id === $actorId) {
                return $response;
            }

            $fallback ??= $response;
        }

        return $fallback;
    }

    /**
     * Aturan unggah foto bukti.
     *
     * `caption` ditulis petugas dan opsional. Sebelum aturan ini ada, panel
     * sudah mengirimkannya dan Laravel membuangnya tanpa galat: petugas melihat
     * "foto tersimpan" sementara kalimatnya lenyap. Maksimal 500, sama dengan
     * kolomnya, supaya panel dapat menghitung mundur sisa karakter.
     *
     * Dipisah supaya dapat diuji tanpa basis data.
     *
     * @return array<string, array<int, string>>
     */
    public static function evidenceRules(): array
    {
        return [
            'photo' => ['required', 'file', 'image'],
            'source' => ['nullable', 'string', 'in:camera,gallery,unknown'],
            'caption' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public static function evidenceMessages(): array
    {
        return [
            'caption.max' => 'Keterangan foto paling banyak 500 karakter.',
            'caption.string' => 'Keterangan foto harus berupa teks.',
        ];
    }

    /**
     * Jalankan satu aksi alur kerja.
     *
     * Menyeragamkan tiga hal yang mudah tercecer bila ditulis berulang: laporan
     * dicari lewat scope yang sama, penolakan alur dijawab 422 dengan pesan
     * yang dibaca petugas, dan jawaban suksesnya berbentuk sama.
     */
    protected function run(string $code, callable $action): JsonResponse
    {
        $report = Report::where('code', $code)->first();

        if (! $report) {
            return $this->notFound();
        }

        try {
            $report = $action($report);
        } catch (WorkflowException $e) {
            return response()->json([
                'error' => ['code' => 'workflow_rejected', 'message' => $e->getMessage()],
            ], 422);
        }

        $report->load(['category', 'opd', 'responder', 'verifier']);

        return (new StaffReportResource($report))->response();
    }

    protected function notFound(): JsonResponse
    {
        return response()->json([
            'error' => ['code' => 'not_found', 'message' => 'Laporan tidak ditemukan.'],
        ], 404);
    }

    /** Gagal izin dijawab 403 JSON, bukan halaman galat HTML. */
    protected function authorize(string $permission): void
    {
        if (! request()->user()?->can($permission)) {
            abort(response()->json([
                'error' => ['code' => 'forbidden', 'message' => 'Anda tidak berwenang melakukan tindakan ini.'],
            ], 403));
        }
    }
}
