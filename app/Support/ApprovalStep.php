<?php

namespace App\Support;

use App\Reimbursement;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Aturan satu langkah approval klaim (Driver/Travel/Entertainment/Medical):
 * siapa yang boleh memproses status saat ini, dan perpindahan status yang
 * hanya berhasil kalau status di database masih sama.
 */
class ApprovalStep
{
    const STALE_MESSAGE = 'Status klaim sudah berubah. Muat ulang halaman lalu coba lagi.';

    /** jabatan yang boleh approve/reject di tiap status. Admin selalu boleh. */
    const ROLES = [
        0 => ['Direktur Operasional'],
        1 => ['Finance', 'HR', 'HR GA'],
        2 => ['Finance Supervisor', 'Owner'],
        11 => ['Finance Manager', 'Owner'],
    ];

    public static function canProcess(User $user, Reimbursement $claim): bool
    {
        $status = (int) $claim->status;
        if (!isset(self::ROLES[$status]) || !JabatanClassifier::hasRole($user->jabatan, self::ROLES[$status])) {
            return false;
        }

        return $status !== 0
            || JabatanClassifier::isAdmin($user->jabatan)
            || $user->isHeadDeptApproverForSubmitter((int) $claim->id_user);
    }

    /**
     * Form detail mengirim status yang dilihat user (current_status). Kalau sudah
     * beda, ini klik ganda atau tab lama -- jangan loncat ke langkah berikutnya.
     */
    public static function isStale(Request $request, Reimbursement $claim): bool
    {
        return $request->filled('current_status')
            && (int) $request->input('current_status') !== (int) $claim->status;
    }

    /** @return bool false kalau orang lain sudah lebih dulu memindahkan status klaim ini. */
    public static function move(Reimbursement $claim, array $changes): bool
    {
        $moved = Reimbursement::where('id', $claim->id)
            ->where('status', $claim->status)
            ->update($changes) === 1;

        if ($moved) {
            $claim->refresh();
        }

        return $moved;
    }

    /** Panggil di dalam transaksi sebelum menulis: kunci klaim & pastikan statusnya belum berubah. */
    public static function lockUnchanged(Reimbursement $claim): void
    {
        $locked = Reimbursement::where('id', $claim->id)
            ->where('status', $claim->status)
            ->lockForUpdate()
            ->value('id');

        if (!$locked) {
            throw ValidationException::withMessages(['status' => [self::STALE_MESSAGE]]);
        }
    }
}
