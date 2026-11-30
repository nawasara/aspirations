<?php

namespace Nawasara\Aspirations\Http\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Nawasara\Registry\Models\MembershipRequest;
use Nawasara\Registry\Models\Opd;
use Nawasara\Registry\Models\SimasProfile;
use Nawasara\Registry\Services\MembershipRequestService;
use Nawasara\Registry\Services\OpdEmployeeDirectory;
use Nawasara\Registry\Support\MembershipResolver;

/**
 * GET /api/v1/staff/aspirations/opd/employees: pegawai OPD pemanggil beserta
 * status petugas Lapor GO, untuk admin OPD (`aspirations.verifier.manage`).
 *
 * Supaya admin OPD dapat MEMILIH siapa yang diajukan (terutama Kabid), bukan
 * mengetik NIP dari ingatan, dan tidak mengajukan orang yang sudah petugas
 * atau sedang menunggu.
 *
 * Daftar pegawainya sendiri milik Registry (OpdEmployeeDirectory): query,
 * urutan, dan kolom dasarnya sama dengan `GET /staff/registry/opd/employees`,
 * yang terbuka bagi semua pegawai. Di sini hanya ditambah dua hal khas GO:
 * peran petugas yang sudah dipegang dan pengajuan yang menunggu.
 *
 * Batasnya:
 *   - **OPD pemanggil saja**, dari MembershipResolver, fail-closed: tanpa
 *     keanggotaan, daftar kosong.
 *   - **Daftar-izin kolom** (present). Tidak ada NIK, email, atau nomor
 *     telepon; NIP memang dibutuhkan untuk pengajuan.
 *   - **Jabatan hanya bantuan memilih.** Yang memutuskan tetap admin Registry
 *     saat menyetujui; direktori SIMAS belum lengkap untuk semua ASN, jadi
 *     pegawai yang tidak muncul tetap dapat diajukan manual dengan NIP.
 *
 * Sempat dibuka untuk semua pegawai di v0.9.20; ditutup lagi di v0.9.21
 * setelah daftar biasanya pindah ke Registry.
 */
class StaffOpdEmployeeController
{
    public function __construct(
        protected MembershipResolver $memberships,
        protected OpdEmployeeDirectory $directory,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $opdId = $this->memberships->opdIdFor($request->user());

        if ($opdId === null) {
            return response()->json(['data' => [], 'meta' => ['reason' => 'not_linked_to_opd']]);
        }

        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $page = $this->directory->paginate($opdId, (string) ($data['q'] ?? ''));

        $nips = collect($page->items())->pluck('nip')->all();
        $officerRoles = $this->officerRolesFor($nips);
        // Tanpa saringan OPD: MembershipRequestService::submit menolak NIP yang
        // masih menunggu di OPD MANA PUN, jadi tombol Ajukan pun harus hilang.
        $pending = MembershipRequest::query()
            ->where('status', MembershipRequest::STATUS_PENDING)
            ->whereIn('nip', $nips)
            ->pluck('role', 'nip')
            ->all();

        $labels = MembershipRequestService::allowedRoles();

        return response()->json([
            'data' => collect($page->items())
                ->map(fn (SimasProfile $p) => static::present($p, $officerRoles[$p->nip] ?? null, $pending[$p->nip] ?? null, $labels))
                ->all(),
            'meta' => [
                'opd' => Opd::whereKey($opdId)->value('name'),
                'roles' => $labels,
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * Satu baris, sebagai DAFTAR-IZIN.
     *
     * @param  array<string,string>  $labels
     * @return array<string, mixed>
     */
    public static function present(SimasProfile $p, ?string $officerRole, ?string $pendingRole, array $labels): array
    {
        $basic = static::presentBasic($p);
        // Dilepas lalu ditambah lagi di akhir: `+` mempertahankan urutan sisi
        // kiri, dan panel mengharapkan synced_at sebagai kolom terakhir.
        unset($basic['synced_at']);

        return $basic + [
            // Sudah petugas GO? Maka tidak perlu diajukan lagi.
            'officer_role' => $officerRole,
            'officer_role_label' => $officerRole ? ($labels[$officerRole] ?? $officerRole) : null,
            // Sudah diajukan dan menunggu? Supaya tidak diajukan dua kali.
            'pending_role' => $pendingRole,
            'pending_role_label' => $pendingRole ? ($labels[$pendingRole] ?? $pendingRole) : null,
            'synced_at' => $p->synced_at?->toIso8601String(),
        ];
    }

    /** Kolom dasar dari Registry: siapa dan di mana. */
    public static function presentBasic(SimasProfile $p): array
    {
        return OpdEmployeeDirectory::present($p);
    }

    public static function isStruktural(?string $jenisJabatan): bool
    {
        return OpdEmployeeDirectory::isStruktural($jenisJabatan);
    }

    /**
     * Peran petugas GO yang sudah dipegang tiap NIP, bila ada.
     *
     * Username akun pegawai adalah NIP (akun dibuat dari direktori Keycloak
     * saat pengajuan disetujui), jadi dicocokkan lewat `username`.
     *
     * @param  array<int,string>  $nips
     * @return array<string,string>  nip → peran
     */
    protected function officerRolesFor(array $nips): array
    {
        if ($nips === []) {
            return [];
        }

        $roleNames = array_keys(MembershipRequestService::allowedRoles());
        $userModel = config('auth.providers.users.model', \App\Models\User::class);

        return $userModel::query()
            ->whereIn('username', $nips)
            ->with('roles:id,name')
            ->get(['id', 'username'])
            ->mapWithKeys(function ($user) use ($roleNames) {
                $held = $user->roles->pluck('name')->intersect($roleNames);
                // Kabid didahulukan bila memegang keduanya.
                $role = $held->contains('lapor-opd-kabid') ? 'lapor-opd-kabid' : $held->first();

                return $role ? [$user->username => $role] : [];
            })
            ->all();
    }
}
