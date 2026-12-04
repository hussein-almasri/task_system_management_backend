<?php

namespace App\Services;

use App\Models\Task;
use App\Models\TaskHistory;
use Illuminate\Support\Carbon;

class TaskHistoryLogger
{
    public function record(Task $task, int $userId, string $action, mixed $oldValue = null, mixed $newValue = null): TaskHistory
    {
        return TaskHistory::query()->create([
            'task_id' => $task->id,
            'user_id' => $userId,
            'action' => $action,
            'old_value' => $this->serializeValue($oldValue),
            'new_value' => $this->serializeValue($newValue),
            'created_at' => now(),
        ]);
    }

    private function serializeValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value) || is_int($value)) {
            return (string) $value;
        }

        if ($value instanceof Carbon) {
            return $value->toDateTimeString();
        }

        return json_encode($value, JSON_UNESCAPED_SLASHES);
    }
}
