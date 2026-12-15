<?php

namespace Nawasara\Aspirations\Http\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Nawasara\Keycloak\Support\KeycloakUserProvisioner;
use Nawasara\Registry\Models\Membership;
use Nawasara\Registry\Models\SimasProfile;
use Nawasara\Registry\Services\MembershipRequestService;
use Nawasara\Registry\Support\MembershipResolver;

/**
 * Admin OPD menetapkan verifikatornya sendiri.
 *
 * ## Kenapa ini ada
 *
 * Menjadikan seseorang verifikator sebelumnya menuntut DUA langkah yang
 * keduanya hanya dapat dilakukan tim Nawasara: memberi peran (layar pengguna
 * `nawasara-core`) dan menautkan ke OPD (layar Registry).
 *
 * Ponorogo punya 21 kecamatan dan puluhan OPD. Menjadikan setiap mutasi,
 * pensiun, dan rotasi jabatan sebagai tiket ke tim pusat berarti laporan
 * menggantung sementara SLA terus berjalan — dan warga yang menagih tidak tahu
 * sebabnya ada di birokrasi internal.
 *
 * ## Kenapa izin yang sudah ada tidak cukup
 *
 * Memberi admin OPD akses ke layar pengguna `nawasara-core` BUKAN jawabannya:
 * layar itu tidak disaring per OPD. Siapa pun yang membukanya dapat mengubah
 * peran seluruh pegawai se-kabupaten. Admin Dinas PU tidak boleh dapat
 * mengubah peran pegawai Dinas Kesehatan.
 *
 * ## Tiga hal yang membuatnya aman dilimpahkan
 *
 * 1. **Dibatasi ke OPD pemegang izin.** `MembershipResolver` yang menentukan,
 *    dan sifat fail-closed-nya terbawa: admin tanpa keanggotaan melihat NOL
 *    pegawai, bukan semuanya.
 * 2. **Hanya peran verifikator** yang dapat diberikan dan dicabut. Admin OPD
 *    tidak boleh dapat menjadikan seseorang developer.
 * 3. **Penautan hanya dari SIMAS.** Sejak v0.9.23 admin OPD dapat menunjuk
 *    pegawai yang BELUM punya akun Nawasara, lewat NIP. Akun dibuat, ditautkan
 *    ke OPD, dan diberi peran dalam satu langkah, tanpa persetujuan admin
 *    Registry (permintaan tim panel, disetujui Pringgo 15 Desember 2026).
 *    Yang membuatnya aman: OPD sasaran diambil dari direktori SIMAS, bukan
 *    dari ketikan admin. Admin hanya dapat menunjuk pegawai yang menurut SIMAS
 *    memang bekerja di OPD-nya, jadi NIP salah ketik atau pegawai dinas lain
 *    ditolak. Pegawai di luar SIMAS tetap lewat pengajuan (Registry).
 *    Pemindahan dari OPD lain (mutasi) juga tetap milik admin Registry.
 */
class StaffOpdMemberController
{
    /**
     * Satu-satunya peran yang boleh disentuh endpoint ini.
     *
     * Ditulis sebagai konstanta, bukan parameter: begitu peran menjadi masukan
     * dari pemanggil, endpoint ini berubah menjadi alat pemberian peran
     * apa pun — dan admin OPD dapat menjadikan dirinya developer.
     */
    public const VERIFIER_ROLE = 'lapor-opd-kabid';

    public function __construct(
        protected MembershipResolver $memberships,
    ) {}

    /**
     * GET /api/v1/staff/aspirations/opd/members
     */
    public function index(Request $request): JsonResponse
    {
        $opdId = $this->memberships->opdIdFor($request->user());

        // Fail-closed: tanpa keanggotaan, tidak melihat siapa pun. Mengandalkan
        // "ingat untuk menautkannya" adalah kebocoran data yang tinggal
        // menunggu waktu.
        if ($opdId === null) {
            return response()->json([
                'data' => [],
                'meta' => ['reason' => 'not_linked_to_opd'],
            ]);
        }

        $ids = $this->activeMemberIds($opdId);

        if ($ids->isEmpty()) {
            return response()->json(['data' => []]);
        }

        $model = config('auth.providers.users.model');
        $users = $model::query()->whereIn('id', $ids)->orderBy('name')->get();

        return response()->json([
            'data' => $users->map(fn ($u) => [
                'id' => $u->getKey(),
                'name' => $u->name,
                'email' => $u->email,
                'is_verifier' => $u->hasRole(self::VERIFIER_ROLE),
            ])->all(),
        ]);
    }

    /**
     * POST /api/v1/staff/aspirations/opd/members/{id}/verifier
     *
     * `{id}` berupa id user Nawasara, ATAU NIP 18 digit untuk pegawai yang
     * belum punya akun (baris dari `GET /opd/employees`). Lewat NIP, akun
     * dibuat dan ditautkan ke OPD bila perlu; lihat assignByNip().
     */
    public function assign(Request $request, string $id): JsonResponse
    {
        $target = static::parseTarget($id);

        if ($target === null) {
            return $this->notFound();
        }

        if ($target['type'] === 'nip') {
            return $this->assignByNip($request, $target['value']);
        }

        // Hanya anggota AKTIF yang dapat dijadikan verifikator (audit keamanan
        // 15 Oktober 2026, temuan R6). Anggota nonaktif sudah tidak punya
        // cakupan OPD di MembershipResolver, jadi peran itu hanya akan
        // menjadi sisa yang aktif kembali tanpa disadari bila keanggotaannya
        // dihidupkan.
        $user = $this->memberOfSameOpd($request, (int) $target['value'], activeOnly: true);

        if ($user instanceof JsonResponse) {
            return $user;
        }

        $user->assignRole(self::VERIFIER_ROLE);
        $this->audit($request, $user, 'Pemeriksa ditetapkan admin OPD', ['provisioned' => false]);

        return response()->json([
            'data' => ['id' => $user->getKey(), 'nip' => $user->username, 'is_verifier' => true, 'provisioned' => false],
        ]);
    }

    /**
     * Tetapkan pemeriksa lewat NIP: buat akun, tautkan ke OPD, beri peran.
     *
     * Urutan pemeriksaannya disengaja: SIMAS dulu (apakah ia memang pegawai
     * OPD ini), baru Akun Kisara (apakah akunnya ada). Membalik urutannya
     * membuat jawaban "belum punya Akun Kisara" membocorkan bahwa NIP pegawai
     * OPD LAIN itu ada.
     */
    protected function assignByNip(Request $request, string $nip): JsonResponse
    {
        $opdId = $this->memberships->opdIdFor($request->user());

        if ($opdId === null) {
            return $this->notLinked();
        }

        $diSimas = SimasProfile::query()
            ->where('nip', $nip)
            ->where('simas_opd_id', $opdId)
            ->where('status', SimasProfile::STATUS_OK)
            ->exists();

        if (! $diSimas) {
            return $this->notFound();
        }

        $person = app(MembershipRequestService::class)->findPerson($nip);

        if (! $person) {
            return response()->json([
                'error' => 'no_kisara_account',
                'message' => 'Pegawai ini belum punya Akun Kisara aktif. Minta ia masuk ke Akun Kisara sekali, lalu coba lagi.',
            ], 422);
        }

        $result = DB::transaction(function () use ($person, $opdId) {
            $user = app(KeycloakUserProvisioner::class)->fromSnapshot($person);
            $provisioned = $user->wasRecentlyCreated;

            $membership = Membership::where('user_id', $user->getKey())->lockForUpdate()->first();

            // Satu akun hanya satu OPD (unik di tabel). Memindahkan pegawai
            // dari OPD lain adalah mutasi: keputusan admin Registry, tidak
            // boleh terjadi diam-diam karena SIMAS sudah lebih dulu berubah.
            if ($membership && (int) $membership->opd_id !== $opdId) {
                return null;
            }

            if (! $membership) {
                Membership::create(['user_id' => $user->getKey(), 'opd_id' => $opdId, 'aktif' => true]);
            } elseif (! $membership->aktif) {
                $membership->update(['aktif' => true]);
            }

            $user->assignRole(self::VERIFIER_ROLE);

            return ['user' => $user, 'provisioned' => $provisioned];
        });

        if ($result === null) {
            return response()->json([
                'error' => 'linked_to_other_opd',
                'message' => 'Pegawai ini masih tertaut ke perangkat daerah lain. Pemindahan dilakukan admin Registry.',
            ], 409);
        }

        $user = $result['user'];
        $this->audit($request, $user, 'Pemeriksa ditetapkan admin OPD', ['provisioned' => $result['provisioned']]);

        return response()->json([
            'data' => [
                'id' => $user->getKey(),
                'nip' => $nip,
                'is_verifier' => true,
                'provisioned' => $result['provisioned'],
            ],
        ]);
    }

    /**
     * DELETE /api/v1/staff/aspirations/opd/members/{id}/verifier
     */
    public function revoke(Request $request, string $id): JsonResponse
    {
        $parsed = static::parseTarget($id);

        if ($parsed === null) {
            return $this->notFound();
        }

        $userId = $parsed['type'] === 'nip' ? $this->userIdForNip($parsed['value']) : (int) $parsed['value'];

        if ($userId === null) {
            return $this->notFound();
        }

        $target = $this->memberOfSameOpd($request, $userId);

        if ($target instanceof JsonResponse) {
            return $target;
        }

        // ⚠️ Jangan biarkan OPD kehilangan verifikator TERAKHIRNYA.
        //
        // Tanpa penjagaan ini, admin dapat mencabut peran dirinya sendiri —
        // dan OPD itu langsung kehilangan seluruh kemampuan verifikasi, yang
        // memulihkannya justru menuntut tim Nawasara lagi. Persis yang hendak
        // dihindari endpoint ini.
        if ($this->isLastVerifier($request, $target)) {
            return response()->json([
                'message' => 'Tidak dapat mencabut satu-satunya pemeriksa di perangkat daerah ini. '
                    .'Tetapkan pemeriksa lain terlebih dahulu.',
            ], 422);
        }

        $opdId = $this->memberships->opdIdFor($request->user());

        $deactivated = DB::transaction(function () use ($target, $opdId) {
            // DELETE pada orang yang memang bukan pemeriksa tidak boleh
            // mengeluarkannya dari OPD: yang diminta mencabut peran, bukan
            // menyingkirkan anggota.
            if (! $target->hasRole(self::VERIFIER_ROLE)) {
                return false;
            }

            $target->removeRole(self::VERIFIER_ROLE);

            $sisa = $target->fresh()->getRoleNames()->all();

            // Keluarkan dari daftar anggota OPD bila pemeriksa adalah
            // satu-satunya alasannya ada di sini. Dinonaktifkan, BUKAN baris
            // user dihapus: `verified_by` di laporan lama dan log audit tetap
            // menunjuk orangnya, dan akses aplikasi lain (asn-portal,
            // workspace) tidak ikut hilang lewat cascade.
            if (! static::shouldDeactivateMembership($sisa, static::defaultRole())) {
                return false;
            }

            return Membership::where('user_id', $target->getKey())
                ->where('opd_id', $opdId)
                ->where('aktif', true)
                ->update(['aktif' => false]) > 0;
        });

        $this->audit($request, $target, 'Pemeriksa dicabut admin OPD', ['membership_deactivated' => $deactivated]);

        return response()->json([
            'data' => [
                'id' => $target->getKey(),
                'nip' => $target->username,
                'is_verifier' => false,
                'membership_deactivated' => $deactivated,
            ],
        ]);
    }

    /**
     * `{id}` dari rute: NIP 18 digit, atau id user (angka lebih pendek).
     *
     * NIP tidak mungkin bertabrakan dengan id user: id 18 digit tidak akan
     * pernah tercapai tabel `users`.
     *
     * @return array{type: 'nip'|'user', value: string}|null
     */
    public static function parseTarget(string $id): ?array
    {
        $id = trim($id);

        if ($id === '' || ! ctype_digit($id)) {
            return null;
        }

        if (strlen($id) === 18) {
            return ['type' => 'nip', 'value' => $id];
        }

        // Id user dimulai dari 1, dan di atas 15 digit pasti bukan id.
        if (strlen($id) > 15 || (int) $id < 1) {
            return null;
        }

        return ['type' => 'user', 'value' => $id];
    }

    /**
     * Apakah keanggotaan OPD dinonaktifkan setelah peran pemeriksa dicabut.
     *
     * Hanya bila TIDAK ada peran lain selain peran bawaan SSO (`guest`).
     * Orang yang masih operator, admin OPD, atau operator hibah tetap butuh
     * keanggotaannya: `ScopedToOpd` di paket lain memakainya, dan mencabutnya
     * membuat datanya terlihat kosong.
     *
     * @param  array<int,string>  $remainingRoles
     */
    public static function shouldDeactivateMembership(array $remainingRoles, string $defaultRole): bool
    {
        return array_values(array_diff($remainingRoles, [$defaultRole])) === [];
    }

    /** Peran bawaan akun SSO; sama dengan yang dipakai KeycloakUserProvisioner. */
    protected static function defaultRole(): string
    {
        $authMode = '\\Nawasara\\Core\\Auth\\AuthMode';

        if (class_exists($authMode) && method_exists($authMode, 'defaultSsoRole')) {
            return (string) $authMode::defaultSsoRole();
        }

        return 'guest';
    }

    /** Username akun pegawai adalah NIP (akun dibuat dari direktori Keycloak). */
    protected function userIdForNip(string $nip): ?int
    {
        $model = config('auth.providers.users.model');
        $id = $model::query()->where('username', $nip)->value('id');

        return $id === null ? null : (int) $id;
    }

    protected function notFound(): JsonResponse
    {
        // 404, bukan 403: memberitahu bahwa seseorang ADA tetapi di OPD lain
        // sudah membocorkan keberadaannya.
        return response()->json([
            'message' => 'Pegawai tidak ditemukan di perangkat daerah Anda.',
        ], 404);
    }

    protected function notLinked(): JsonResponse
    {
        return response()->json([
            'message' => 'Anda belum tertaut ke perangkat daerah mana pun.',
        ], 403);
    }

    /** @param  array<string,mixed>  $extra */
    protected function audit(Request $request, mixed $target, string $message, array $extra): void
    {
        $props = ['user_id' => $target->getKey(), 'nip' => $target->username, 'role' => self::VERIFIER_ROLE] + $extra;

        Log::info('aspirations.verifier '.$message, $props + ['actor_id' => $request->user()?->getAuthIdentifier()]);

        if (function_exists('activity')) {
            activity('aspirations')
                ->performedOn($target)
                ->causedBy($request->user())
                ->withProperties($props)
                ->log($message);
        }
    }

    /**
     * Pastikan sasaran benar-benar se-OPD dengan pemanggil.
     *
     * @return mixed Model pengguna, atau JsonResponse bila ditolak
     */
    protected function memberOfSameOpd(Request $request, int $id, bool $activeOnly = false): mixed
    {
        $opdId = $this->memberships->opdIdFor($request->user());

        if ($opdId === null) {
            return $this->notLinked();
        }

        // Pencabutan (`$activeOnly` false) tetap menerima anggota nonaktif:
        // membersihkan peran verifikator dari pegawai yang sudah dinonaktifkan
        // justru yang diinginkan.
        $seOpd = DB::table('nawasara_registry_memberships')
            ->where('opd_id', $opdId)
            ->where('user_id', $id)
            ->when($activeOnly, fn ($q) => $q->where('aktif', true))
            ->exists();

        if (! $seOpd) {
            return $this->notFound();
        }

        $model = config('auth.providers.users.model');

        return $model::findOrFail($id);
    }

    /**
     * Pengguna dengan keanggotaan AKTIF di OPD ini.
     *
     * Audit keamanan 15 Oktober 2026, temuan R6: daftar ini dulu memuat juga
     * keanggotaan yang sudah dinonaktifkan, sehingga pegawai yang dimutasi
     * atau pensiun masih dapat dijadikan verifikator. MembershipResolver
     * sendiri hanya membaca keanggotaan aktif; daftar di sini disamakan.
     */
    protected function activeMemberIds(int $opdId): \Illuminate\Support\Collection
    {
        return DB::table('nawasara_registry_memberships')
            ->where('opd_id', $opdId)
            ->where('aktif', true)
            ->distinct()
            ->pluck('user_id');
    }

    protected function isLastVerifier(Request $request, mixed $target): bool
    {
        if (! $target->hasRole(self::VERIFIER_ROLE)) {
            return false;
        }

        $opdId = $this->memberships->opdIdFor($request->user());

        // Hanya anggota aktif yang dihitung: verifikator nonaktif tidak dapat
        // memverifikasi apa pun, jadi menghitungnya membiarkan OPD kehilangan
        // verifikator terakhirnya yang sungguh bekerja.
        $ids = $this->activeMemberIds($opdId);

        $model = config('auth.providers.users.model');

        $jumlah = $model::query()
            ->whereIn('id', $ids)
            ->get()
            ->filter(fn ($u) => $u->hasRole(self::VERIFIER_ROLE))
            ->count();

        return $jumlah <= 1;
    }
}
