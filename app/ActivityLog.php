<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class ActivityLog extends Model
{
    use \App\Support\KeepsDateFormat;
    protected $table = 'activity_logs';

    protected $guarded = [];
}
