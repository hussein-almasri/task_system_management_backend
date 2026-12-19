<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskArchiveComment extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'task_archive_id',
        'source_comment_id',
        'source_task_id',
        'source_user_id',
        'author_name',
        'author_email',
        'author_role',
        'comment',
        'comment_created_at',
        'comment_updated_at',
        'comment_deleted_at',
    ];

    protected function casts(): array
    {
        return [
            'task_archive_id' => 'integer',
            'source_comment_id' => 'integer',
            'source_task_id' => 'integer',
            'source_user_id' => 'integer',
            'comment_created_at' => 'datetime',
            'comment_updated_at' => 'datetime',
            'comment_deleted_at' => 'datetime',
        ];
    }

    public function archive(): BelongsTo
    {
        return $this->belongsTo(TaskArchive::class, 'task_archive_id');
    }
}
