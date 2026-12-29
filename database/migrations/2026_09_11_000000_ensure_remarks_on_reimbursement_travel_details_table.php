<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dulu bernama sama persis dengan migration 2026_04_17_000001, sehingga "migrate" mati dengan
 * "Cannot declare class" di database yang belum menjalankan keduanya. Aman dijalankan ulang.
 */
class EnsureRemarksOnReimbursementTravelDetailsTable extends Migration
{
    /**
     * Per-cost-line free-text note (mis. "Hotel for 18-20 Aug 2026" saat
     * hotel/tiket PP multi-hari digabung jadi satu baris klaim). Berbeda
     * dari `reimbursement.remark` (satu untuk seluruh submission) dan dari
     * `destination` (keterangan tujuan/rute).
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('reimbursement_travel_details')) {
            Schema::table('reimbursement_travel_details', function (Blueprint $table) {
                if (!Schema::hasColumn('reimbursement_travel_details', 'remarks')) {
                    $table->string('remarks', 191)->nullable()->after('destination');
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        // Kolom remarks milik migration 2026_04_17_000001; jangan dihapus dari sini.
    }
}
