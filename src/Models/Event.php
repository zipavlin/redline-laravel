<?php

namespace Zipavlin\Redline\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Event extends Model
{
    use HasUuids;

    protected $connection = 'redline';

    protected $table = 'redline_events';

    protected $fillable = [
        'type',
        'report_id',
        'subject_type',
        'subject_id',
        'actor_id',
        'context',
        'report_snapshot',
    ];

    protected $casts = [
        'context' => 'array',
        'report_snapshot' => 'array',
    ];

    public const UPDATED_AT = null;

    public function report(): BelongsTo
    {
        // Archived rows stay readable, so their events must still reach them.
        return $this->belongsTo(Report::class, 'report_id')->withTrashed();
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
