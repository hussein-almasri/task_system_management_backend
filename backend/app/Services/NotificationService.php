<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\Task;

class NotificationService
{
    public function notifyRecipients(
        Task $task,
        int $actorId,
        array $recipientIds,
        string $type,
        string $title,
        string $message,
    ): void {
        $recipientIds = array_values(array_unique(array_map('intval', $recipientIds)));

        foreach ($recipientIds as $recipientId) {
            if ($recipientId === $actorId) {
                continue;
            }

            Notification::query()->create([
                'user_id' => $recipientId,
                'task_id' => $task->id,
                'type' => $type,
                'title' => $title,
                'message' => $message,
                'is_read' => false,
                'created_at' => now(),
            ]);
        }
    }
}
