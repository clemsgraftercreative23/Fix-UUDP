<?php

namespace App\Support;

class JabatanClassifier
{
    /**
     * Users end up with an empty/'-' jabatan after being demoted from an
     * admin-like role (see UseraplikasiController::remove_jabatan history).
     * Treat those the same as 'karyawan' so they still see the employee
     * sidebar/menu instead of being mislabeled "Admin" with no menu at all.
     */
    public static function isEmployeeLike(?string $jabatan): bool
    {
        return in_array($jabatan, ['karyawan', '-', '', null], true);
    }

    /**
     * Owner and Finance are both allowed to trigger "Sync ke Accurate"
     * (Finance Supervisor is a distinct jabatan and not included here).
     */
    public static function canSyncAccurate(?string $jabatan): bool
    {
        return in_array($jabatan, ['Owner', 'Finance', 'superadmin', 'admin'], true);
    }

    /**
     * Reversing a sync deletes the entry from Accurate's real books, so it's
     * scoped narrower than "Sync ke Accurate" itself -- same roles allowed
     * to reset a settlement (Finance is intentionally excluded here).
     */
    public static function canReverseAccurateSync(?string $jabatan): bool
    {
        return in_array($jabatan, ['Owner', 'superadmin', 'admin'], true);
    }

    /**
     * Moving an already-approved claim back to an earlier approval step is a
     * superadmin-only correction tool (Owner/Finance are intentionally excluded).
     */
    public static function canRollbackApproval(?string $jabatan): bool
    {
        return self::isAdmin($jabatan);
    }

    /** Admin selalu boleh; selain itu harus salah satu dari $roles. */
    public static function hasRole(?string $jabatan, array $roles): bool
    {
        return self::isAdmin($jabatan) || in_array($jabatan, $roles, true);
    }

    /** The two jabatans treated as full admin throughout this app (sidebar's whole "Setting" menu is gated on this same check). */
    public static function isAdmin(?string $jabatan): bool
    {
        return in_array($jabatan, ['superadmin', 'admin'], true);
    }
}
