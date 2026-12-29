<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class ApprovalReminderLog extends Model
{
    use \App\Support\KeepsDateFormat;
    protected $table = 'approval_reminder_logs';

    protected $guarded = [];

    protected $casts = [
        'provider_response' => 'array',
        'metadata' => 'array',
        'scheduled_for' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function reminder()
    {
        return $this->belongsTo('App\ApprovalReminder', 'approval_reminder_id');
    }
}