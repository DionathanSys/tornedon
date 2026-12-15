<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankSlipRequest extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'sent_at' => 'datetime', 'due_at' => 'datetime', 'completed_at' => 'datetime',
        'query_attempted_at' => 'datetime', 'query_dispatched_at' => 'datetime', 'query_finished_at' => 'datetime', 'error_notified_at' => 'datetime',
    ];

    public function bankSlip(): BelongsTo
    {
        return $this->belongsTo(BankSlip::class)->withTrashed();
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
