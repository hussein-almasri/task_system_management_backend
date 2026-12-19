<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskArchiveHistory extends Model
{
    protected $table = 'task_archive_history';

    public $timestamps = false;

    protected $fillable = [
        'task_archive_id',
        'source_history_id',
        'source_task_id',
        'sequence',
        'source_user_id',
        'actor_name',
        'actor_email',
        'actor_role',
        'action',
        'old_value',
        'new_value',
        'event_created_at',
    ];

    protected function casts(): array
    {
        return [
            'task_archive_id' => 'integer',
            'source_history_id' => 'integer',
            'source_task_id' => 'integer',
            'sequence' => 'integer',
            'source_user_id' => 'integer',
            'event_created_at' => 'datetime',
        ];
    }

    public function archive(): BelongsTo
    {
        return $this->belongsTo(TaskArchive::class, 'task_archive_id');
    }
}
