<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TaskArchive extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'source_task_id',
        'title',
        'description',
        'status',
        'priority',
        'due_date',
        'source_created_by',
        'creator_name',
        'creator_email',
        'creator_role',
        'source_department_id',
        'department_name',
        'task_created_at',
        'task_updated_at',
        'task_deleted_at',
        'archiver_user_id',
        'archiver_name',
        'archiver_email',
        'archiver_role',
        'archived_at',
    ];

    protected function casts(): array
    {
        return [
            'source_task_id' => 'integer',
            'source_created_by' => 'integer',
            'source_department_id' => 'integer',
            'archiver_user_id' => 'integer',
            'due_date' => 'datetime',
            'task_created_at' => 'datetime',
            'task_updated_at' => 'datetime',
            'task_deleted_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    public function history(): HasMany
    {
        return $this->hasMany(TaskArchiveHistory::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(TaskArchiveAssignment::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(TaskArchiveComment::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(TaskArchiveAttachment::class);
    }
}
