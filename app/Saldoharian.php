<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class Saldoharian extends Model
{
    use \App\Support\KeepsDateFormat;

  // public $timestamps = false;
    protected $table = "saldoharian";

    protected $guarded = [];
    public function getDateFormat() {
        return 'Y-m-d H:i:s';
    }


}
