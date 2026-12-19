<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskArchiveAssignment extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'task_archive_id',
        'source_assignment_id',
        'source_task_id',
        'source_user_id',
        'assignee_name',
        'assignee_email',
        'assignee_role',
        'is_responsible',
        'assigned_at',
    ];

    protected function casts(): array
    {
        return [
            'task_archive_id' => 'integer',
            'source_assignment_id' => 'integer',
            'source_task_id' => 'integer',
            'source_user_id' => 'integer',
            'is_responsible' => 'boolean',
            'assigned_at' => 'datetime',
        ];
    }

    public function archive(): BelongsTo
    {
        return $this->belongsTo(TaskArchive::class, 'task_archive_id');
    }
}
