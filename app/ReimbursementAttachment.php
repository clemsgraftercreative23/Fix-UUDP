<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class ReimbursementAttachment extends Model
{
    use \App\Support\KeepsDateFormat;
    protected $table = 'reimbursement_attachments';

    protected $guarded = [];
}
