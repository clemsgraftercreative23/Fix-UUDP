{{-- Hasil sync belum pasti (App\Support\AccurateSyncState). Expects $data (App\Reimbursement). --}}
@if (\App\Support\AccurateSyncState::of($data) === \App\Support\AccurateSyncState::SYNCING)
    <div class="alert alert-info text-left" style="max-width:900px;margin:0 auto 12px auto;">
        Sinkronisasi ke Accurate sedang berjalan. Silakan muat ulang halaman ini beberapa saat lagi.
    </div>
@else
    <div class="alert alert-warning text-left" style="max-width:900px;margin:0 auto 12px auto;">
        <strong>Hasil sync ke Accurate tidak diketahui.</strong>
        Pembayaran mungkin sudah tercatat, jadi Sync dan Reset dikunci supaya tidak tercatat dua kali.
        Cari keterangan <strong>{{ $data->no_reimbursement }}</strong> di menu Pembayaran Accurate, lalu catat hasilnya.
        @if (!empty($data->accurate_sync_message))
            <br><small>Pesan terakhir: {{ $data->accurate_sync_message }}</small>
        @endif

        @if (\App\Support\JabatanClassifier::canReverseAccurateSync(auth()->user()->jabatan))
            <form action="{{ route('pencairan-reimbursement.resolve-accurate', $data->id) }}" method="POST" style="display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin-top:8px;" onsubmit="return confirm('Sudah dicek langsung di Accurate?');">
                @csrf
                <button type="submit" name="outcome" value="missing" class="btn btn-warning btn-sm">Belum ada di Accurate</button>
                <input type="text" name="accurate_record_no" maxlength="100" class="form-control form-control-sm" style="width:auto;" placeholder="No. transaksi (opsional)" aria-label="Nomor transaksi Accurate">
                <button type="submit" name="outcome" value="exists" class="btn btn-success btn-sm">Sudah ada di Accurate</button>
            </form>
        @else
            <br><small>Hanya Owner/Superadmin yang dapat mencatat hasilnya.</small>
        @endif
    </div>
@endif
