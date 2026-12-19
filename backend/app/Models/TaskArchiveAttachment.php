<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskArchiveAttachment extends Model
{
    public const CLEANUP_PENDING = 'pending';

    public const CLEANUP_COMPLETED = 'completed';

    public const CLEANUP_MISSING = 'missing';

    public const CLEANUP_FAILED = 'failed';

    public const CLEANUP_UNSAFE = 'unsafe';

    public const CLEANUP_STATUSES = [
        self::CLEANUP_PENDING,
        self::CLEANUP_COMPLETED,
        self::CLEANUP_MISSING,
        self::CLEANUP_FAILED,
        self::CLEANUP_UNSAFE,
    ];

    public $timestamps = false;

    protected $fillable = [
        'task_archive_id',
        'source_attachment_id',
        'source_task_id',
        'source_user_id',
        'uploader_name',
        'uploader_email',
        'uploader_role',
        'file_path',
        'file_name',
        'file_type',
        'file_size',
        'attachment_created_at',
        'cleanup_status',
        'cleanup_attempts',
        'cleanup_attempted_at',
        'cleanup_completed_at',
        'last_cleanup_error',
    ];

    protected function casts(): array
    {
        return [
            'task_archive_id' => 'integer',
            'source_attachment_id' => 'integer',
            'source_task_id' => 'integer',
            'source_user_id' => 'integer',
            'file_size' => 'integer',
            'attachment_created_at' => 'datetime',
            'cleanup_status' => 'string',
            'cleanup_attempts' => 'integer',
            'cleanup_attempted_at' => 'datetime',
            'cleanup_completed_at' => 'datetime',
        ];
    }

    public function archive(): BelongsTo
    {
        return $this->belongsTo(TaskArchive::class, 'task_archive_id');
    }
}
