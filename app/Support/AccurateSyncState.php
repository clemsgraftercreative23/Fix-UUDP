<?php

namespace App\Support;

use App\Reimbursement;

/**
 * Status reimbursement.accurate_sync_status selama hasil kirim ke Accurate belum
 * pasti. Status lain (pending, synced, failed, reversed) dibaca apa adanya.
 */
class AccurateSyncState
{
    /** Sedang dikirim; dipasang sebelum memanggil Accurate supaya klik kedua ditolak. */
    const SYNCING = 'syncing';

    /** Terkirim tapi jawabannya tidak pasti (timeout, 5xx, gagal simpan). Harus dicek manual. */
    const UNKNOWN = 'unknown';

    /** Jauh di atas durasi sync terlama; lewat dari ini berarti PHP mati di tengah pengiriman. */
    const STALE_AFTER_MINUTES = 15;

    public static function of(Reimbursement $claim): ?string
    {
        $status = $claim->accurate_sync_status;

        if ($status === self::SYNCING
            && (!$claim->updated_at || $claim->updated_at->lt(now()->subMinutes(self::STALE_AFTER_MINUTES)))) {
            return self::UNKNOWN;
        }

        return $status;
    }

    /** Alasan menolak Sync/Reset selama hasilnya belum pasti, atau null kalau aman. */
    public static function blockedReason(Reimbursement $claim): ?string
    {
        $status = self::of($claim);

        if ($status === self::SYNCING) {
            return 'Sinkronisasi ke Accurate untuk data ini sedang berjalan. Silakan muat ulang halaman beberapa saat lagi.';
        }

        if ($status === self::UNKNOWN) {
            return 'Hasil sync sebelumnya tidak diketahui, pembayaran mungkin sudah tercatat di Accurate. Silakan cek di Accurate, lalu catat hasilnya di halaman detail.';
        }

        return null;
    }
}
