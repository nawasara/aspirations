<?php

namespace Nawasara\Aspirations\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Nawasara\Aspirations\Exceptions\OfficerAssignmentException;
use Nawasara\Keycloak\Support\KeycloakUserProvisioner;
use Nawasara\Registry\Models\Membership;
use Nawasara\Registry\Models\SimasProfile;
use Nawasara\Registry\Services\MembershipRequestService;

/**
 * Memberi dan mencabut peran petugas Lapor GO pada pegawai satu OPD.
 *
 * Dipakai dua jalur yang aturannya sama:
 *   - admin OPD menetapkan pemeriksa (`StaffOpdMemberController`, JWT staf),
 *   - aplikasi ber-token mengangkat admin OPD (`OpdAdminController`).
 *
 * Satu tempat, karena aturannya mudah bergeser bila disalin: OPD sasaran
 * diambil dari SIMAS (bukan dari ketikan pemanggil), satu akun hanya satu OPD,
 * dan keanggotaan baru dinonaktifkan bila tidak ada peran lain yang
 * membutuhkannya.
 *
 * Peran yang boleh diberikan DIPILIH pemanggil di kode (konstanta), tidak
 * pernah dari masukan permintaan: begitu peran menjadi masukan, endpoint mana
 * pun menjadi alat untuk menjadikan seseorang developer.
 */
class OpdOfficerAssignment
{
    public function __construct(
        protected MembershipRequestService $requests,
        protected KeycloakUserProvisioner $provisioner,
    ) {}

    /**
     * Beri `$role` kepada pegawai ber-NIP `$nip` di OPD `$opdId`.
     *
     * Akun lokal dibuat dari direktori Keycloak bila belum ada, lalu
     * ditautkan ke OPD (atau keanggotaannya dihidupkan lagi), semuanya dalam
     * satu transaksi. Idempoten: memanggil dua kali tidak membuat apa pun
     * ganda.
     *
     * Urutan pemeriksaan disengaja: SIMAS dulu, baru Akun Kisara. Membaliknya
     * membuat jawaban "belum punya Akun Kisara" membocorkan bahwa NIP pegawai
     * OPD LAIN itu ada.
     *
     * @return array{user: Authenticatable, provisioned: bool}
     *
     * @throws OfficerAssignmentException
     */
    public function assignByNip(int $opdId, string $nip, string $role): array
    {
        if (! $this->isInOpdDirectory($nip, $opdId)) {
            throw new OfficerAssignmentException(
                OfficerAssignmentException::NOT_IN_OPD,
                'Pegawai tidak ditemukan di perangkat daerah ini.',
            );
        }

        $person = $this->requests->findPerson($nip);

        if (! $person) {
            throw new OfficerAssignmentException(
                OfficerAssignmentException::NO_KISARA_ACCOUNT,
                'Pegawai ini belum punya Akun Kisara aktif. Minta ia masuk ke Akun Kisara sekali, lalu coba lagi.',
            );
        }

        $result = DB::transaction(function () use ($person, $opdId, $role) {
            $user = $this->provisioner->fromSnapshot($person);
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

            $user->assignRole($role);

            return ['user' => $user, 'provisioned' => $provisioned];
        });

        if ($result === null) {
            throw new OfficerAssignmentException(
                OfficerAssignmentException::LINKED_TO_OTHER_OPD,
                'Pegawai ini masih tertaut ke perangkat daerah lain. Pemindahan dilakukan admin Registry.',
            );
        }

        return $result;
    }

    /**
     * Cabut `$role` dari `$user` di OPD `$opdId`.
     *
     * Mencabut peran yang memang tidak dipegang tidak mengubah apa pun:
     * yang diminta mencabut peran, bukan menyingkirkan anggota.
     *
     * Keanggotaan dinonaktifkan, BUKAN baris user dihapus: `verified_by` di
     * laporan lama dan log audit tetap menunjuk orangnya, dan akses aplikasi
     * lain (asn-portal, workspace) tidak ikut hilang lewat cascade.
     *
     * @return bool apakah keanggotaan OPD ikut dinonaktifkan
     */
    public function revoke(Authenticatable $user, int $opdId, string $role): bool
    {
        return DB::transaction(function () use ($user, $opdId, $role) {
            if (! $user->hasRole($role)) {
                return false;
            }

            $user->removeRole($role);

            if (! static::shouldDeactivateMembership($user->fresh()->getRoleNames()->all(), static::defaultRole())) {
                return false;
            }

            return Membership::where('user_id', $user->getKey())
                ->where('opd_id', $opdId)
                ->where('aktif', true)
                ->update(['aktif' => false]) > 0;
        });
    }

    /** Apakah NIP ini, menurut SIMAS, bekerja di OPD ini. */
    public function isInOpdDirectory(string $nip, int $opdId): bool
    {
        return SimasProfile::query()
            ->where('nip', $nip)
            ->where('simas_opd_id', $opdId)
            ->where('status', SimasProfile::STATUS_OK)
            ->exists();
    }

    /**
     * Apakah keanggotaan OPD dinonaktifkan setelah sebuah peran dicabut.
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
    public static function defaultRole(): string
    {
        $authMode = '\\Nawasara\\Core\\Auth\\AuthMode';

        if (class_exists($authMode) && method_exists($authMode, 'defaultSsoRole')) {
            return (string) $authMode::defaultSsoRole();
        }

        return 'guest';
    }
}
