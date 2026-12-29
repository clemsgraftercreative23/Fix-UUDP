<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class Listpengajuan extends Model
{
    use \App\Support\KeepsDateFormat;

  // public $timestamps = false;
    protected $table = "list_pengajuan";

    protected $guarded = [];
    public function getDateFormat() {
        return 'Y-m-d H:i:s';
    }


}
