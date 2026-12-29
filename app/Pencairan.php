<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class Pencairan extends Model
{
    use \App\Support\KeepsDateFormat;

  // public $timestamps = false;
    protected $table = "pencairan";

    protected $guarded = [];
    public function getDateFormat() {
        return 'Y-m-d H:i:s';
    }


}
