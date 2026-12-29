<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class ReimbursementMedicalExpense extends Model
{
    use \App\Support\KeepsDateFormat;
    //
    protected $guarded = [];

}
