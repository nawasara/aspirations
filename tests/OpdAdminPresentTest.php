<?php

namespace Nawasara\Aspirations\Tests;

use Illuminate\Support\Collection;
use Nawasara\Aspirations\Http\Api\OpdAdminController;
use Nawasara\Aspirations\Services\OpdOfficerAssignment;
use Nawasara\Registry\Models\Membership;
use Nawasara\Registry\Models\Opd;
use Nawasara\Registry\Models\SimasProfile;
use PHPUnit\Framework\TestCase;

/**
 * Kelola admin OPD lewat token (OpdAdminController).
 *
 * Yang diuji adalah keluaran yang salahnya tidak menghasilkan galat: kolom
 * yang ikut terkirim, dan status admin yang tampak benar padahal tidak.
 */
class OpdAdminPresentTest extends TestCase
{
    public function test_opd_memuat_jumlah_dan_daftar_admin_urut_nama(): void
    {
        $opd = new Opd(['code' => 'DISKOMINFO', 'name' => 'Dinas Kominfo']);

        $out = OpdAdminController::presentOpd($opd, new Collection([
            $this->membership(1, 'Zainal', '199001012020121001', 'rahasia@ponorogo.go.id'),
            $this->membership(1, 'Ani', '199202022020122002', 'ani@ponorogo.go.id'),
        ]));

        $this->assertSame([
            'code' => 'DISKOMINFO',
            'name' => 'Dinas Kominfo',
            'admin_count' => 2,
            'admins' => [
                ['nip' => '199202022020122002', 'name' => 'Ani'],
                ['nip' => '199001012020121001', 'name' => 'Zainal'],
            ],
        ], $out);
    }

    /** Daftar-izin: email, id user, dan kolom lain tidak ikut, ada di mana pun. */
    public function test_email_dan_id_tidak_bocor(): void
    {
        $opd = new Opd(['code' => 'X', 'name' => 'X']);
        $opd->id = 7;

        $raw = json_encode(OpdAdminController::presentOpd($opd, new Collection([
            $this->membership(7, 'Ani', '199202022020122002', 'penanda-bocor@ponorogo.go.id'),
        ])));

        $this->assertStringNotContainsString('penanda-bocor', $raw);
        $this->assertStringNotContainsString('"id"', $raw);
    }

    public function test_opd_tanpa_admin(): void
    {
        $out = OpdAdminController::presentOpd(new Opd(['code' => 'X', 'name' => 'X']), new Collection);

        $this->assertSame(0, $out['admin_count']);
        $this->assertSame([], $out['admins']);
    }

    public function test_admin_bila_peran_dan_anggota_aktif_di_opd_ini(): void
    {
        $out = OpdAdminController::presentEmployee($this->profile(), true, $this->membershipRow(5, true), 5, true);

        $this->assertTrue($out['is_admin']);
        $this->assertNull($out['linked_opd_code']);
    }

    /**
     * ⚠️ Peran tanpa keanggotaan aktif tidak memberi cakupan apa pun
     * (MembershipResolver hanya membaca yang aktif). Menyebutnya admin akan
     * membuat super admin mengira OPD itu sudah punya admin.
     */
    public function test_bukan_admin_bila_keanggotaan_nonaktif(): void
    {
        $out = OpdAdminController::presentEmployee($this->profile(), true, $this->membershipRow(5, false), 5, true);

        $this->assertFalse($out['is_admin']);
    }

    public function test_tertaut_opd_lain_menyebut_kodenya(): void
    {
        $membership = $this->membershipRow(9, true);
        $membership->setRelation('opd', new Opd(['code' => 'DINKES']));

        $out = OpdAdminController::presentEmployee($this->profile(), true, $membership, 5, true);

        $this->assertFalse($out['is_admin']);
        $this->assertSame('DINKES', $out['linked_opd_code']);
    }

    public function test_belum_punya_akun(): void
    {
        $out = OpdAdminController::presentEmployee($this->profile(), false, null, 5, false);

        $this->assertFalse($out['has_account']);
        $this->assertFalse($out['is_admin']);
        $this->assertSame('199001012020121001', $out['nip']);
        $this->assertSame('Pranata Komputer', $out['jabatan']);
    }

    /** Pindah ke service tidak boleh mengubah aturan nonaktifkan keanggotaan. */
    public function test_aturan_nonaktif_keanggotaan_tetap(): void
    {
        $this->assertTrue(OpdOfficerAssignment::shouldDeactivateMembership(['guest'], 'guest'));
        $this->assertFalse(OpdOfficerAssignment::shouldDeactivateMembership(['guest', 'lapor-opd-kabid'], 'guest'));
    }

    private function profile(): SimasProfile
    {
        return new SimasProfile([
            'nip' => '199001012020121001',
            'nama' => 'Budi',
            'nama_jabatan' => 'Pranata Komputer',
            'jenis_jabatan' => 'Fungsional',
            'unit' => 'Bidang TIK',
        ]);
    }

    private function membershipRow(int $opdId, bool $aktif): Membership
    {
        return new Membership(['user_id' => 1, 'opd_id' => $opdId, 'aktif' => $aktif]);
    }

    private function membership(int $opdId, string $name, string $nip, string $email): Membership
    {
        $user = new class extends \Illuminate\Database\Eloquent\Model
        {
            protected $guarded = [];
        };
        $user->forceFill(['id' => 99, 'name' => $name, 'username' => $nip, 'email' => $email]);

        $m = $this->membershipRow($opdId, true);
        $m->setRelation('user', $user);

        return $m;
    }
}
