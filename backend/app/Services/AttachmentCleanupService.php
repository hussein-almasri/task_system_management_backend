<?php

namespace App\Services;

use App\Models\TaskArchiveAttachment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Service responsible for the cleanup logic of a single archived attachment.
 * Contains the state-transition rules and idempotency guarantees.
 *
 * Instances are not meant to be stateful between calls; all status is persisted
 * in the database row. This service is used by the job and the sweeper.
 */
class AttachmentCleanupService
{
    /**
     * Allowed cleanup statuses (constants on TaskArchiveAttachment).
     *
     * @var array<string, string>
     */
    protected const ALLOWED_STATES_TO_PROCESS = [
        \App\Jobs\AttachmentCleanupJob::class => [
            \App\TaskArchiveAttachment::CLEANUP_PENDING,
            \App\TaskArchiveAttachment::CLEANUP_FAILED,
        ],
    ];

    /**
     * Terminal states that must not be processed again automatically.
     *
     * @var array<string, string>
     */
    protected const TERMINAL_STATES = [
        \App\TaskArchiveAttachment::CLEANUP_COMPLETED,
        \App\TaskArchiveAttachment::CLEANUP_MISSING,
        \App\TaskArchiveAttachment::CLEANUP_UNSAFE,
    ];

    /**
     * Process one attachment row.
     *
     * Only pending and failed rows are processed. Terminal states are left untouched.
     * The row is locked via a DB save (optimistic concurrency is handled by the
     * job's lockName + database unique constraints where applicable).
     *
     * @param int $attachmentId
     *
     * @return void
     */
    public function process(int $attachmentId): void
    {
        $attachment = TaskArchiveAttachment::lockRelease(
            // MySQL / SQLite compatible advisory lock pattern:
            // we use a simple save-based approach; the job's own lockName is
            // supplemented here with a database-level check.
            function () use ($attachmentId): ?TaskArchiveAttachment {
                return TaskArchiveAttachment::find($attachmentId);
            }
        );

        if ($attachment === null) {
            return; // row does not exist
        }

        // Terminal states must not be processed again
        if (in_array($attachment->cleanup_status, self::TERMINAL_STATES)) {
            return; // nothing to do; status is already final
        }

        // Only process pending and failed states
        if (! in_array($attachment->cleanup_status, [
            \App\TaskArchiveAttachment::CLEANUP_PENDING,
            \App\TaskArchiveAttachment::CLEANUP_FAILED,
        ])) {
            return;
        }

        // --- Path validation safety checks (mirroring the job logic) ---
        $filePath = $attachment->file_path;
        $shouldDelete = true;
        $errorMessage = null;

        // Reject absolute Windows paths
        if (preg_match('/^[A-Z]:\\\\/i', $filePath)) {
            $shouldDelete = false;
            $errorMessage = 'Absolute Windows path detected';
        }

        // Reject UNC paths
        if (preg_match('/^\\\\\\\\/i', $filePath)) {
            $shouldDelete = false;
            $errorMessage = 'UNC path detected';
        }

        // Reject URI/scheme paths
        if (preg_match('/^[a-zA-Z]+:/\\\/i', $filePath) || preg_match('/^file:/i', $filePath)) {
            $shouldDelete = false;
            $errorMessage = 'URI/scheme path detected';
        }

        // Reject NUL bytes or control characters
        if (preg_match('/[\x00-\x1f]/', $filePath)) {
            $shouldDelete = false;
            $errorMessage = 'Control characters detected in path';
        }

        // Reject paths with backslashes if canonical format uses forward slashes
        if (preg_match('/\\\\/', $filePath)) {
            $shouldDelete = false;
            $errorMessage = 'Path contains backslashes; expected forward-slash format';
        }

        // Reject empty segments, '.', or '..' path components
        $components = explode('/', $filePath);
        foreach ($components as $component) {
            if ($component === '' || $component === '.' || $component === '..') {
                $shouldDelete = false;
                $errorMessage = 'Path contains empty segments or . or ..';
                break;
            }
        }

        // Reject encoded traversal
        if (preg_match('/%2e|%2e%2e/i', $filePath)) {
            $shouldDelete = false;
            $errorMessage = 'Encoded path traversal detected';
        }

        // Reject invalid filename characters
        if (preg_match('/[<>:"/\\\\|?*]/', $filePath)) {
            $shouldDelete = false;
            $errorMessage = 'Path contains invalid filename characters';
        }

        // Verify path is within the expected storage root
        $expectedRoot = storage_path('app/private').'/task-attachments/';
        if ($shouldDelete) {
            if (! starts_with(realpath($filePath), $expectedRoot)) {
                $shouldDelete = false;
                $errorMessage = 'Path is outside the expected storage root';
            }
        }

        // Verify filename matches UUID.extension format
        if ($shouldDelete) {
            $filename = basename($filePath);
            if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.([a-z0-9]+)$/i', $filename)) {
                $shouldDelete = false;
                $errorMessage = 'Filename does not match expected UUID.extension format';
            }
        }

        // Verify task ID in path matches attachment's source_task_id
        if ($shouldDelete) {
            if (preg_match('/^task-attachments\/(\d+)\//', $filePath, $matches)) {
                $pathTaskId = (int) $matches[1];
                if ($pathTaskId !== $attachment->source_task_id) {
                    $shouldDelete = false;
                    $errorMessage = 'Task ID in path does not match attachment source_task_id';
                }
            }
        }

        // Check for symlinks
        if ($shouldDelete) {
            if (! extension_loaded('ftp') && ! class_exists(\Illuminate\Support\Facades\Storage::class)) {
                // skip symlink check if Storage facade not available
            } else {
                $disk = Storage::disk('local');
                if ($disk->exists($filePath) && $disk->isSymbolicLink($filePath)) {
                    $shouldDelete = false;
                    $errorMessage = 'Path is a symbolic link; cannot safely delete';
                }
            }
        }

        // If path is unsafe, mark as 'unsafe' without deleting
        if (! $shouldDelete) {
            $attachment->cleanup_status = \App\TaskArchiveAttachment::CLEANUP_UNSAFE;
            $attachment->last_cleanup_error = $errorMessage;
            $attachment->cleanup_attempts++;
            $attachment->cleanup_attempted_at = now();
            $attachment->save();
            Log::warning("Attachment cleanup unsafe {$attachmentId}: {$errorMessage}");
            return;
        }

        // Attempt file deletion
        try {
            $deleted = @Storage::disk('local')->delete($filePath);
            if ($deleted) {
                $attachment->cleanup_status = \App\TaskArchiveAttachment::CLEANUP_COMPLETED;
                $attachment->cleanup_completed_at = now();
                $attachment->cleanup_attempts++;
                $attachment->save();
                Log::info("Attachment cleanup completed {$attachmentId}: {$attachment->file_path}");
            } elseif (! $disk->exists($filePath)) {
                // File already missing - successful terminal outcome
                $attachment->cleanup_status = \App\TaskArchiveAttachment::CLEANUP_MISSING;
                $attachment->cleanup_attempts++;
                $attachment->cleanup_attempted_at = now();
                $attachment->save();
                Log::info("Attachment cleanup: file already missing {$attachmentId}");
            } else {
                // Deletion failed for a non-transient reason; keep as failed
                $attachment->cleanup_status = \App\TaskArchiveAttachment::CLEANUP_FAILED;
                $attachment->last_cleanup_error = 'File delete returned false but no exception';
                $attachment->cleanup_attempts++;
                $attachment->cleanup_attempted_at = now();
                $attachment->save();
                Log::warn("Attachment cleanup: delete returned false {$attachmentId}");
            }
        } catch (\Exception $e) {
            // Transient storage error - mark as failed, preserve metadata
            $attachment->cleanup_status = \App\TaskArchiveAttachment::CLEANUP_FAILED;
            $attachment->last_cleanup_error = $e->getMessage();
            $attachment->cleanup_attempts++;
            $attachment->cleanup_attempted_at = now();
            $attachment->save();
            Log::error("Attachment cleanup failed {$attachmentId}: {$e->getMessage()}");
        }
    }
}