<?php

namespace Nawasara\Aspirations\Tests;

use Nawasara\Aspirations\Http\Api\StaffOpdMemberController;
use PHPUnit\Framework\TestCase;

/**
 * Tetapkan / cabut pemeriksa oleh admin OPD (v0.9.23).
 *
 * Yang diuji adalah dua keputusan yang salahnya tidak menghasilkan galat:
 * `{id}` yang terbaca sebagai hal yang keliru, dan keanggotaan OPD yang
 * dinonaktifkan padahal masih dipakai peran lain.
 */
class StaffOpdMemberTest extends TestCase
{
    public function test_nip_18_digit_dibaca_sebagai_nip(): void
    {
        $this->assertSame(
            ['type' => 'nip', 'value' => '199001012020121001'],
            StaffOpdMemberController::parseTarget('199001012020121001'),
        );
    }

    public function test_angka_pendek_dibaca_sebagai_id_user(): void
    {
        $this->assertSame(['type' => 'user', 'value' => '42'], StaffOpdMemberController::parseTarget('42'));
    }

    /**
     * NIP dengan spasi atau titik ditolak, bukan dibersihkan: panel mengirim
     * NIP dari `GET /opd/employees`, jadi bentuk lain berarti panel keliru.
     */
    public function test_masukan_aneh_ditolak(): void
    {
        foreach (['', '0', 'abc', '1990 0101', '19900101.2020121001', '-5', '1234567890123456', '12345678901234567890'] as $id) {
            $this->assertNull(StaffOpdMemberController::parseTarget($id), "'{$id}' harus ditolak");
        }
    }

    /**
     * Pemeriksa murni (hanya peran bawaan SSO tersisa) dikeluarkan dari
     * daftar anggota OPD: itu yang diminta tim panel.
     */
    public function test_nonaktif_bila_hanya_peran_bawaan_tersisa(): void
    {
        $this->assertTrue(StaffOpdMemberController::shouldDeactivateMembership(['guest'], 'guest'));
        $this->assertTrue(StaffOpdMemberController::shouldDeactivateMembership([], 'guest'));
    }

    /**
     * ⚠️ Operator, admin OPD, atau operator hibah tetap butuh keanggotaannya:
     * `ScopedToOpd` di paket lain membacanya, dan menonaktifkannya membuat
     * data mereka terlihat kosong.
     */
    public function test_tetap_anggota_bila_masih_punya_peran_lain(): void
    {
        $this->assertFalse(StaffOpdMemberController::shouldDeactivateMembership(['guest', 'lapor-opd-operator'], 'guest'));
        $this->assertFalse(StaffOpdMemberController::shouldDeactivateMembership(['lapor-opd-admin'], 'guest'));
        $this->assertFalse(StaffOpdMemberController::shouldDeactivateMembership(['hibah-operator'], 'guest'));
    }
}
