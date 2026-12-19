<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as Kernel as BaseKernel;
use App\Console\Commands\AttachmentCleanupSweeperCommand;

class Kernel extends BaseKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param \Illuminate\Console\Scheduling\Schedule $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule): void
    {
        // Run the attachment cleanup sweeper every 15 minutes.
        // This window is short enough to keep backlog small but frequent enough
        // to ensure lost dispatches are recovered promptly.
        $schedule->command(AttachmentCleanupSweeperCommand::class)
            ->every FifteenMinutes()
            ->onSuccess(function () {
                // Log success at INFO level; no further action needed.
            })
            ->onFailure(function (\Throwable $exception) {
                Log::error('Attachment cleanup sweeper failed: '.$exception->getMessage());
            });
    }
}