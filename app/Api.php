<?php

namespace App;
use Illuminate\Database\Eloquent\Model;

class Api extends Model

{
    use \App\Support\KeepsDateFormat;

    protected $fillable = [
        'token', 'session'
    ];

}