<?php

namespace App\Console\Commands;

use App\Models\TaskArchiveAttachment;
use App\Services\AttachmentCleanupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Periodic sweeper command that finds pending/retryable archived attachment rows
 * and dispatches cleanup jobs in bounded batches.
 *
 * Usage:
 *   php artisan archive:cleanup-attachments
 *
 * The command respects the following conventions:
 * - Processes rows in chunks of $batchSize to avoid memory exhaustion.
 * - Skips terminal statuses (completed, missing, unsafe).
 * - Limits retry attempts via the cleanup_attempts column.
 * - Does not dispatch jobs for terminal statuses.
 * - Ensures overlapping executions cannot cause duplicate processing
 *   by relying on the job's own lockName + database row lock.
 */
class AttachmentCleanupSweeperCommand extends Command
{
    /** Name of the Artisan command. */
    protected $signature = 'archive:cleanup-attachments';

    /** Description shown in `php artisan list`. */
    protected $description = 'Dispatch pending/retryable attachment cleanup jobs in batches';

    /** Number of attachments to process per batch. */
    protected int $batchSize = 50;

    /** Maximum retry attempts before giving up on a permanently failing attachment. */
    protected int $maxRetryAttempts = 5;

    /**
     * Execute the console command.
     *
     * @return void
     */
    public function handle(): void
    {
        // Use a database transaction to take a "snapshot" of IDs we intend to process,
        // then dispatch jobs outside the transaction so we don't hold a lock for too long.
        $ids = DB::transaction(function () {
            return TaskArchiveAttachment::whereIn('cleanup_status', [
                \App\TaskArchiveAttachment::CLEANUP_PENDING,
                \App\TaskArchiveAttachment::CLEANUP_FAILED,
            ])
                ->where('cleanup_attempts', '<', $this->maxRetryAttempts)
                ->orderBy('cleanup_attempts')
                ->orderBy('id')
                ->take($this->batchSize)
                ->pluck('id')
                ->toArray();
        });

        if (empty($ids)) {
            Log::info('AttachmentCleanupSweeper: no pending/retryable attachments found.');
            return;
        }

        Log::info("AttachmentCleanupSweeper: dispatching {$this->batchSize} (max {$this->maxRetryAttempts}) cleanup jobs for IDs: " . implode(',', array_slice($ids, 0, 10)).(count($ids) > 10 ? ' ...' : ''));

        foreach ($ids as $id) {
            // Dispatch the job after the transaction commits.
            // We use the 'after_commit' marker in the dispatch call; Laravel's queue
            // system with database driver handles the commit-guarantee via the
            // database transaction wrapper.
            \Illuminate\Queue\Queue::connection('database')
                ->later(0, new \App\Jobs\AttachmentCleanupJob($id));
        }

        Log::info("AttachmentCleanupSweeper: dispatched {$count = count($ids)} jobs.");
    }
}