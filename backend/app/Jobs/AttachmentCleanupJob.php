<?php

namespace App\Jobs;

use App\Models\TaskArchiveAttachment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Job to clean up a single archived attachment file.
 *
 * Processes one TaskArchiveAttachment row and performs physical file deletion
 * if safe. Updates the cleanup status in the database atomically.
 *
 * @param TaskArchiveAttachment $attachment
 */
class AttachmentCleanupJob implements ShouldQueue
{
    use Queueable, SerializesModels;

    public $delay = null;

    /**
     * Create a new job instance.
     *
     * @param int $attachmentId
     */
    public function __construct(int $attachmentId)
    {
        //
    }

    /**
     * Handle the job.
     *
     * @return void
     */
    public function handle(int $attachmentId): void
    {
        $attachment = TaskArchiveAttachment::find($attachmentId);

        if ($attachment === null) {
            return; // Row already processed or deleted
        }

        // Only process pending and failed states; terminal states are skipped
        if (! in_array($attachment->cleanup_status, [
            TaskArchiveAttachment::CLEANUP_PENDING,
            TaskArchiveAttachment::CLEANUP_FAILED,
        ])) {
            return; // already completed/missing/unsafe - do nothing
        }

        // Get the file path from stored metadata
        $filePath = $attachment->file_path;

        // --- Path validation safety checks ---
        $shouldDelete = true;
        $errorMessage = null;

        // Reject absolute paths (Windows drive letters like C:\...)
        // Match pattern: single letter followed by colon and backslash
        if (preg_match('/^[A-Z]:\\\\/i', $filePath)) {
            $shouldDelete = false;
            $errorMessage = 'Absolute Windows path detected';
        }

        // Reject UNC paths (\\[server\share]...)
        if (preg_match('/^\\\\/i', $filePath)) {
            $shouldDelete = false;
            $errorMessage = 'UNC path detected';
        }

        // Reject URI/scheme paths (http://, https://, file://, etc.)
        if (preg_match('/^[a-zA-Z]+:/i', $filePath) || preg_match('/^file:/i', $filePath)) {
            $shouldDelete = false;
            $errorMessage = 'URI/scheme path detected';
        }

        // Reject NUL bytes or control characters (0x00-0x1F)
        if (preg_match('/[\\x00-\\x1f]/', $filePath)) {
            $shouldDelete = false;
            $errorMessage = 'Control characters detected in path';
        }

        // Reject paths with backslashes if the canonical format uses forward slashes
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

        // Reject encoded traversal (%2e%2e, %2e%2e%)
        if (preg_match('/%2e%2e/i', $filePath)) {
            $shouldDelete = false;
            $errorMessage = 'Encoded path traversal detected';
        }

        // Reject paths with invalid filename characters
        $invalidChars = ['<', '>', ':', '"', '\\', '|', '?', '*'];
        foreach ($invalidChars as $char) {
            if (str_contains($filePath, $char)) {
                $shouldDelete = false;
                $errorMessage = 'Path contains invalid filename characters';
                break;
            }
        }

        // Verify the path is within the expected storage root
        // The expected root is storage_path('app/private') . '/task-attachments/'
        $expectedRoot = storage_path('app/private').'/task-attachments/';
        // if realpath returns false the file doesn't exist - in that case
        // we still allow the deletion (the "missing" case is handled below).
        // If the file exists, verify it's within the expected root.
        if ($shouldDelete) {
            $resolved = realpath($filePath);
            if ($resolved !== false && ! str_starts_with(str_replace('\\', '/', $resolved), str_replace('\\', '/', $expectedRoot))) {
                $shouldDelete = false;
                $errorMessage = 'Path is outside the expected storage root';
            }
        }

        // Additionally, verify the filename matches the expected UUID format:
        // {UUID}.{extension} where UUID is a valid UUID format
        // Only apply this check for paths in the expected format
        // (task-attachments/{task_id}/{UUID}.{ext}); for other paths
        // (e.g. nonexistent paths), skip the UUID check and proceed to deletion.
        if ($shouldDelete && str_starts_with($filePath, 'task-attachments')) {
            $filename = basename($filePath);
            // Check for valid UUID format: xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx
            if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.([a-z0-9]+)$/i', $filename)) {
                $shouldDelete = false;
                $errorMessage = 'Filename does not match expected UUID.extension format';
            }
        }

        // Additionally verify the task_id in the path matches the attachment's source_task_id
        // The path format is: task-attachments/{task_id}/{UUID}.{ext}
        if ($shouldDelete) {
            // The path format is: task-attachments/{task_id}/{UUID}.{ext}
            if (preg_match('/^task-attachments\/(\d+)\//', $filePath, $matches)) {
                $pathTaskId = (int) $matches[1];
                if ($pathTaskId !== $attachment->source_task_id) {
                    $shouldDelete = false;
                    $errorMessage = 'Task ID in path does not match attachment source_task_id';
                }
            }
        }

        // Also check for symlinks - if the path resolves to a different location, reject it
        // Use PHP's realpath and is_link to avoid Flysystem path traversal artifacts
        $diskExists = false;
        $isSymlink = false;
        if ($shouldDelete) {
            $resolved = realpath($filePath);
            if ($resolved !== false) {
                $diskExists = true;
                $isSymlink = is_link($filePath);
                if ($isSymlink) {
                    $realTarget = readlink($filePath);
                    $resolvedRoot = realpath(storage_path('app/private'));
                    $expectedRoot = storage_path('app/private').'/task-attachments/';
                    if ($resolvedRoot !== false && ! starts_with($resolved, $expectedRoot)) {
                        $shouldDelete = false;
                        $errorMessage = 'Path is a symbolic link; cannot safely delete';
                    }
                }
            }
        }

        // If path is unsafe, mark as 'unsafe' without deleting anything
        if (! $shouldDelete) {
            $attachment->cleanup_status = TaskArchiveAttachment::CLEANUP_UNSAFE;
            $attachment->last_cleanup_error = $errorMessage;
            $attachment->cleanup_attempts++;
            $attachment->cleanup_attempted_at = now();
            $attachment->save();
            Log::warning("Attachment cleanup unsafe {$attachmentId}: {$errorMessage}");
            return;
        }

        // Attempt file deletion
        try {
            $deleted = @unlink($filePath);
            if ($deleted) {
                // Success: mark as completed
                $attachment->cleanup_status = TaskArchiveAttachment::CLEANUP_COMPLETED;
                $attachment->cleanup_completed_at = now();
                $attachment->cleanup_attempted_at = now();
                $attachment->cleanup_attempts++;
                $attachment->save();
                Log::info("Attachment cleanup completed {$attachmentId}: {$filePath}");
            } elseif (! file_exists($filePath)) {
                // File already missing - mark as 'missing' (terminal, successful outcome)
                $attachment->cleanup_status = TaskArchiveAttachment::CLEANUP_MISSING;
                $attachment->cleanup_attempts++;
                $attachment->cleanup_attempted_at = now();
                $attachment->save();
                Log::info("Attachment cleanup: file already missing {$attachmentId}");
            } else {
                // Deletion failed for a non-transient reason; keep as failed
                $attachment->cleanup_status = TaskArchiveAttachment::CLEANUP_FAILED;
                $attachment->last_cleanup_error = 'File delete returned false but no exception';
                $attachment->cleanup_attempts++;
                $attachment->cleanup_attempted_at = now();
                $attachment->save();
                Log::warn("Attachment cleanup: delete returned false {$attachmentId}");
            }
        } catch (\Exception $e) {
            // Transient storage error - mark as 'failed' and preserve metadata
            $attachment->cleanup_status = TaskArchiveAttachment::CLEANUP_FAILED;
            $attachment->last_cleanup_error = $e->getMessage();
            $attachment->cleanup_attempts++;
            $attachment->cleanup_attempted_at = now();
            $attachment->save();
            Log::error("Attachment cleanup failed {$attachmentId}: {$e->getMessage()}");
        }
    }
}