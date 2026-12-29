<?php

namespace App\Support;

use App\Reimbursement;
use App\User;

/**
 * Siapa yang boleh melihat sebuah klaim reimbursement. Dipakai semua halaman
 * detail/print, supaya karyawan tidak bisa membuka klaim orang lain dengan
 * mengganti ID di URL.
 */
class ClaimAccess
{
    public static function canView(?User $user, ?Reimbursement $claim): bool
    {
        if (!$user || !$claim) {
            return false;
        }

        return (int) $claim->id_user === (int) $user->id
            || !JabatanClassifier::isEmployeeLike($user->jabatan)
            || $user->isHeadDeptApproverForSubmitter((int) $claim->id_user);
    }

    /** 404 kalau klaim tidak ada (atau jenisnya beda), 403 kalau bukan haknya. */
    public static function findViewableOrAbort($id, ?int $type = null): Reimbursement
    {
        $claim = Reimbursement::find($id);
        abort_if(!$claim || ($type !== null && (int) $claim->reimbursement_type !== $type), 404);
        abort_unless(self::canView(auth()->user(), $claim), 403);

        return $claim;
    }
}
