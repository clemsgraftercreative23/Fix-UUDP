<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kolom-kolom ini MEDIUMINT (maks 8.388.607). Karena koneksi memakai strict=false,
 * nominal di atas itu dipotong diam-diam. parking sudah INT sejak awal.
 */
class WidenAmountColumnsOnReimbursementDriverTable extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('reimbursement_driver') || !in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::statement('ALTER TABLE reimbursement_driver MODIFY toll INT NOT NULL, MODIFY gasoline INT NOT NULL, MODIFY others INT NOT NULL, MODIFY subtotal INT NOT NULL');
    }

    public function down()
    {
        // Tidak dikembalikan: menyempitkan kolom bisa memotong data.
    }
}
