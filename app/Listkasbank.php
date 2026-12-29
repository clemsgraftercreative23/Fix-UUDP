<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class Listkasbank extends Model
{
    use \App\Support\KeepsDateFormat;

  // public $timestamps = false;
    protected $table = "listkasbank";

    protected $guarded = [];
    public function getDateFormat() {
        return 'Y-m-d H:i:s';
    }


}
