<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class Budgetproject extends Model
{
    use \App\Support\KeepsDateFormat;

  // public $timestamps = false;
    protected $table = "budgetproject";

    protected $guarded = [];
    public function getDateFormat() {
        return 'Y-m-d H:i:s';
    }


}
