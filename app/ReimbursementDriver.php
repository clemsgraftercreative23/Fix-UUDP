<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class ReimbursementDriver extends Model
{
    use \App\Support\KeepsDateFormat;

  // public $timestamps = false;
    protected $table = "reimbursement_driver";
    protected $guarded = [];


    protected $cast = [
      'date' => 'date'
    ];
}
