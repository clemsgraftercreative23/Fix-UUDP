<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class ApprovalReminder extends Model
{
    use \App\Support\KeepsDateFormat;
    protected $table = 'approval_reminders';

    protected $guarded = [];

    protected $casts = [
        'metadata' => 'array',
        'is_active' => 'boolean',
        'send_count' => 'integer',
        'source_status' => 'integer',
        'first_due_at' => 'datetime',
        'next_send_at' => 'datetime',
        'expires_at' => 'datetime',
        'last_sent_at' => 'datetime',
        'last_attempt_at' => 'datetime',
        'stopped_at' => 'datetime',
    ];

    public function subject()
    {
        return $this->morphTo();
    }

    public function logs()
    {
        return $this->hasMany('App\ApprovalReminderLog', 'approval_reminder_id');
    }
}