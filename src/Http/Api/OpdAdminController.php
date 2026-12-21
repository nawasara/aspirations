<?php

namespace Nawasara\Aspirations\Http\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Nawasara\Aspirations\Exceptions\OfficerAssignmentException;
use Nawasara\Aspirations\Services\OpdOfficerAssignment;
use Nawasara\Registry\Models\Membership;
use Nawasara\Registry\Models\Opd;
use Nawasara\Registry\Models\SimasProfile;
use Nawasara\Registry\Services\OpdEmployeeDirectory;

/**
 * Kelola admin OPD Lapor GO lewat token aplikasi (nawasara/api).
 *
 * Diminta untuk halaman super admin Panel GO: siapa admin di tiap perangkat
 * daerah, dan mengangkat atau mencabutnya tanpa tiket ke tim Nawasara.
 *
 * ## Batasnya
 *
 * - **Hanya peran `lapor-opd-admin`.** Konstanta, bukan masukan. Token ini
 *   tidak dapat dipakai memberi peran lain.
 * - **OPD dari SIMAS.** Pegawai hanya dapat diangkat di OPD tempat ia
 *   bekerja menurut direktori SIMAS. NIP salah ketik atau pegawai dinas lain
 *   dijawab 404. Aturannya di OpdOfficerAssignment, sama dengan jalur
 *   "tetapkan pemeriksa" milik admin OPD.
 * - **Mutasi tetap milik admin Registry.** Pegawai yang masih tertaut ke OPD
 *   lain dijawab 409, tidak dipindahkan diam-diam.
 * - **Daftar-izin kolom.** Hanya NIP, nama, dan data jabatan. Tanpa email,
 *   nomor telepon, atau id baris lokal; pemanggil memegang NIP dan kode OPD.
 *
 * Pencabutan admin terakhir sebuah OPD SENGAJA dibolehkan, berbeda dari
 * pemeriksa terakhir: pemanggilnya pengelola pusat, dan OPD tanpa admin masih
 * dapat diangkatkan admin baru lewat endpoint yang sama.
 *
 * Scope: `aspirations.opd-admin.read` untuk GET, `aspirations.opd-admin.write`
 * untuk POST dan DELETE.
 */
class OpdAdminController extends Controller
{
    public const ADMIN_ROLE = 'lapor-opd-admin';

    public function __construct(
        protected OpdOfficerAssignment $assignment,
    ) {}

    /**
     * GET /api/v1/aspirations/opds
     *
     * Semua OPD beserta adminnya. Tanpa paginasi: jumlah OPD terbatas
     * (puluhan), dan halaman super admin memang butuh semuanya sekaligus.
     */
    public function index(): JsonResponse
    {
        $opds = Opd::query()->orderBy('name')->get(['id', 'code', 'name']);
        $admins = $this->adminsByOpd();

        return response()->json([
            'data' => $opds->map(fn (Opd $opd) => static::presentOpd($opd, $admins->get($opd->id, collect())))->all(),
            'meta' => ['total' => $opds->count()],
        ]);
    }

    /**
     * GET /api/v1/aspirations/opds/{code}
     */
    public function show(string $code): JsonResponse
    {
        $opd = $this->findOpd($code);

        if (! $opd) {
            return $this->opdNotFound();
        }

        return response()->json([
            'data' => static::presentOpd($opd, $this->adminsByOpd($opd->id)->get($opd->id, collect())),
        ]);
    }

    /**
     * GET /api/v1/aspirations/opds/{code}/employees/{nip}
     *
     * Data pegawai di OPD ini menurut SIMAS, untuk memastikan orangnya sebelum
     * diangkat. Pegawai OPD lain dijawab 404, sama dengan NIP yang tidak ada.
     */
    public function employee(string $code, string $nip): JsonResponse
    {
        $opd = $this->findOpd($code);

        if (! $opd) {
            return $this->opdNotFound();
        }

        $profile = SimasProfile::query()
            ->where('nip', $nip)
            ->where('simas_opd_id', $opd->id)
            ->where('status', SimasProfile::STATUS_OK)
            ->first();

        if (! $profile) {
            return $this->employeeNotFound();
        }

        $user = $this->userByNip($nip);
        $membership = $user ? Membership::with('opd:id,code')->where('user_id', $user->getKey())->first() : null;

        return response()->json([
            'data' => static::presentEmployee($profile, $user !== null, $membership, $opd->id, $user?->hasRole(self::ADMIN_ROLE) ?? false),
        ]);
    }

    /**
     * POST /api/v1/aspirations/opds/{code}/admins/{nip}
     *
     * Idempoten: mengangkat orang yang sudah admin menjawab 200 yang sama.
     */
    public function assign(Request $request, string $code, string $nip): JsonResponse
    {
        $opd = $this->findOpd($code);

        if (! $opd) {
            return $this->opdNotFound();
        }

        try {
            $result = $this->assignment->assignByNip($opd->id, $nip, self::ADMIN_ROLE);
        } catch (OfficerAssignmentException $e) {
            return response()->json(['error' => $e->reason, 'message' => $e->getMessage()], $e->getStatusCode());
        }

        $user = $result['user'];
        $this->audit($request, $user, $opd, 'Admin OPD diangkat lewat API', ['provisioned' => $result['provisioned']]);

        return response()->json([
            'data' => [
                'nip' => $nip,
                'name' => $user->name,
                'opd_code' => $opd->code,
                'is_admin' => true,
                'provisioned' => $result['provisioned'],
            ],
        ]);
    }

    /**
     * DELETE /api/v1/aspirations/opds/{code}/admins/{nip}
     *
     * Keanggotaan OPD ikut dinonaktifkan hanya bila tak ada peran lain yang
     * membutuhkannya (lihat OpdOfficerAssignment::revoke()).
     */
    public function revoke(Request $request, string $code, string $nip): JsonResponse
    {
        $opd = $this->findOpd($code);

        if (! $opd) {
            return $this->opdNotFound();
        }

        $user = $this->userByNip($nip);

        // Keanggotaan nonaktif tetap diterima: membersihkan peran admin dari
        // pegawai yang sudah dinonaktifkan justru yang diinginkan.
        $isMember = $user && Membership::where('user_id', $user->getKey())->where('opd_id', $opd->id)->exists();

        if (! $isMember) {
            return $this->employeeNotFound();
        }

        $deactivated = $this->assignment->revoke($user, $opd->id, self::ADMIN_ROLE);
        $this->audit($request, $user, $opd, 'Admin OPD dicabut lewat API', ['membership_deactivated' => $deactivated]);

        return response()->json([
            'data' => [
                'nip' => $nip,
                'name' => $user->name,
                'opd_code' => $opd->code,
                'is_admin' => false,
                'membership_deactivated' => $deactivated,
            ],
        ]);
    }

    /**
     * Satu OPD dan adminnya, sebagai daftar-izin.
     *
     * @param  Collection<int, Membership>  $adminMemberships
     * @return array<string, mixed>
     */
    public static function presentOpd(Opd $opd, Collection $adminMemberships): array
    {
        $admins = $adminMemberships
            ->map(fn (Membership $m) => ['nip' => $m->user?->username, 'name' => $m->user?->name])
            ->sortBy('name')
            ->values()
            ->all();

        return [
            'code' => $opd->code,
            'name' => $opd->name,
            'admin_count' => count($admins),
            'admins' => $admins,
        ];
    }

    /**
     * Satu pegawai, sebagai daftar-izin: kolom dasar Registry ditambah status
     * akun dan admin.
     *
     * `linked_opd_code` diisi bila pegawai masih tertaut ke OPD LAIN, supaya
     * pemanggil tahu sebelum POST bahwa jawabannya akan 409.
     *
     * @return array<string, mixed>
     */
    public static function presentEmployee(SimasProfile $p, bool $hasAccount, ?Membership $membership, int $opdId, bool $hasAdminRole): array
    {
        $memberHere = $membership && (int) $membership->opd_id === $opdId && $membership->aktif;

        return OpdEmployeeDirectory::present($p) + [
            'has_account' => $hasAccount,
            // Admin berarti peran DAN keanggotaan aktif di OPD ini: peran
            // tanpa keanggotaan tidak memberi cakupan apa pun.
            'is_admin' => $memberHere && $hasAdminRole,
            'linked_opd_code' => $membership && (int) $membership->opd_id !== $opdId ? $membership->opd?->code : null,
        ];
    }

    /**
     * Keanggotaan aktif pemegang peran admin, dikelompokkan per OPD.
     *
     * Satu query (keanggotaan + user + peran), bukan satu per OPD.
     *
     * @return Collection<int, Collection<int, Membership>>
     */
    protected function adminsByOpd(?int $opdId = null): Collection
    {
        return Membership::query()
            ->where('aktif', true)
            ->when($opdId !== null, fn ($q) => $q->where('opd_id', $opdId))
            ->whereHas('user.roles', fn ($q) => $q->where('name', self::ADMIN_ROLE))
            ->with('user:id,name,username')
            ->get()
            ->groupBy('opd_id');
    }

    protected function findOpd(string $code): ?Opd
    {
        return Opd::query()->where('code', $code)->first(['id', 'code', 'name']);
    }

    /** Username akun pegawai adalah NIP (akun dibuat dari direktori Keycloak). */
    protected function userByNip(string $nip): mixed
    {
        $model = config('auth.providers.users.model');

        return $model::query()->where('username', $nip)->first();
    }

    protected function opdNotFound(): JsonResponse
    {
        return response()->json(['error' => 'opd_not_found', 'message' => 'Perangkat daerah tidak ditemukan.'], 404);
    }

    protected function employeeNotFound(): JsonResponse
    {
        return response()->json([
            'error' => OfficerAssignmentException::NOT_IN_OPD,
            'message' => 'Pegawai tidak ditemukan di perangkat daerah ini.',
        ], 404);
    }

    /**
     * Jejak siapa mengubah apa. Pelakunya token, bukan orang, jadi id dan nama
     * token yang dicatat; `api.log` mencatat permintaannya sendiri.
     *
     * @param  array<string, mixed>  $extra
     */
    protected function audit(Request $request, mixed $target, Opd $opd, string $message, array $extra): void
    {
        $token = $request->attributes->get('api_token');

        $props = [
            'nip' => $target->username,
            'opd_code' => $opd->code,
            'role' => self::ADMIN_ROLE,
            'api_token_id' => $token?->getKey(),
            'api_token_name' => $token?->name,
        ] + $extra;

        Log::info('aspirations.opd_admin '.$message, $props + ['user_id' => $target->getKey()]);

        if (function_exists('activity')) {
            activity('aspirations')
                ->performedOn($target)
                ->withProperties($props)
                ->log($message);
        }
    }
}
