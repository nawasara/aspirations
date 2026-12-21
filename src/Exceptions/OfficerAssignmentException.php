<?php

namespace Nawasara\Aspirations\Exceptions;

use RuntimeException;

/**
 * Penetapan petugas OPD yang ditolak (OpdOfficerAssignment).
 *
 * `reason` adalah kode mesin yang stabil untuk pemanggil; pesannya ditulis
 * untuk dibaca orang, karena panel menampilkannya apa adanya.
 */
class OfficerAssignmentException extends RuntimeException
{
    /** NIP tidak ada di direktori SIMAS untuk OPD itu. Sama dengan "tidak ada". */
    public const NOT_IN_OPD = 'not_in_opd';

    /** Pegawai belum punya Akun Kisara aktif, jadi akun lokal tak bisa dibuat. */
    public const NO_KISARA_ACCOUNT = 'no_kisara_account';

    /** Masih tertaut ke OPD lain; pemindahan adalah keputusan admin Registry. */
    public const LINKED_TO_OTHER_OPD = 'linked_to_other_opd';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public function getStatusCode(): int
    {
        return match ($this->reason) {
            self::NOT_IN_OPD => 404,
            self::LINKED_TO_OTHER_OPD => 409,
            default => 422,
        };
    }
}
