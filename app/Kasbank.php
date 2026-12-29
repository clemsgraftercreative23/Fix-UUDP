<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class Kasbank extends Model
{
    use \App\Support\KeepsDateFormat;

  // public $timestamps = false;
    protected $table = "kasbank";

    protected $guarded = [];
    public function getDateFormat() {
        return 'Y-m-d H:i:s';
    }


}
