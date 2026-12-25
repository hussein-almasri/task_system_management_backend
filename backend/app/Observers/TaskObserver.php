<?php

namespace App\Observers;

use App\Models\Task;
use App\Models\TaskHistory;
use Illuminate\Support\Facades\Auth;

class TaskObserver
{
    /**
     * Handle the Task "creating" event.
     *
     * Automatically set the completed_at to null when a task is created.
     */
    public function creating(Task $task): void
    {
        $task->completed_at = null;
    }

    /**
     * Handle the Task "created" event.
     *
     * Log the task creation activity.
     */
    public function created(Task $task): void
    {
        $this->logActivity(
            task: $task,
            userId: Auth::id() ?? $task->created_by,
            action: 'created',
            oldValue: null,
            newValue: $task->title,
        );
    }

    /**
     * Handle the Task "updating" event.
     *
     * Automatically fill completed_at when status changes to completed,
     * and set it to null when status changes away from completed.
     */
    public function updating(Task $task): void
    {
        if ($task->isDirty('status')) {
            if ($task->status === 'completed') {
                $task->completed_at = now();
            } elseif ($task->getOriginal('status') === 'completed') {
                $task->completed_at = null;
            }
        }
    }

    /**
     * Handle the Task "updated" event.
     *
     * Log status changes and other important updates.
     */
    public function updated(Task $task): void
    {
        // Log status change
        if ($task->isDirty('status')) {
            $this->logActivity(
                task: $task,
                userId: Auth::id() ?? $task->created_by,
                action: 'status_changed',
                oldValue: $task->getOriginal('status'),
                newValue: $task->status,
            );
        }

        // Log due_date change
        if ($task->isDirty('due_date')) {
            $this->logActivity(
                task: $task,
                userId: Auth::id() ?? $task->created_by,
                action: 'due_date_changed',
                oldValue: $task->getOriginal('due_date')?->format('Y-m-d') ?? null,
                newValue: $task->due_date?->format('Y-m-d') ?? null,
            );
        }

        // Log priority change
        if ($task->isDirty('priority')) {
            $this->logActivity(
                task: $task,
                userId: Auth::id() ?? $task->created_by,
                action: 'priority_changed',
                oldValue: $task->getOriginal('priority'),
                newValue: $task->priority,
            );
        }

        // Log general task updates (title, description, department_id)
        $oldValues = [];
        $newValues = [];
        foreach (['title', 'description', 'department_id'] as $field) {
            if ($task->isDirty($field)) {
                $oldValues[$field] = $task->getOriginal($field);
                $newValues[$field] = $task->{$field};
            }
        }

        if (! empty($oldValues)) {
            $this->logActivity(
                task: $task,
                userId: Auth::id() ?? $task->created_by,
                action: 'task_updated',
                oldValue: $oldValues,
                newValue: $newValues,
            );
        }
    }

    /**
     * Handle the Task "deleted" event.
     *
     * Log the task soft deletion activity.
     */
    public function deleted(Task $task): void
    {
        // Force deletion permanently removes the task row, so a history row
        // referencing it would violate the task_history.task_id foreign key.
        // The archive service snapshots history before purging it, therefore
        // no operational history entry can (or should) be written here.
        if ($task->isForceDeleting()) {
            return;
        }

        $this->logActivity(
            task: $task,
            userId: Auth::id() ?? $task->created_by,
            action: 'deleted',
            oldValue: null,
            newValue: $task->title,
        );
    }

    /**
     * Handle the Task "restored" event.
     *
     * Log the task restoration activity.
     */
    public function restored(Task $task): void
    {
        $this->logActivity(
            task: $task,
            userId: Auth::id() ?? $task->created_by,
            action: 'restored',
            oldValue: null,
            newValue: $task->title,
        );
    }

    /**
     * Log an activity to the task_history table.
     *
     * @param  array{task: Task, userId: int|null, action: string, oldValue: mixed, newValue: mixed}  $parameters
     */
    protected function logActivity(Task $task, int $userId, string $action, mixed $oldValue = null, mixed $newValue = null): void
    {
        TaskHistory::create([
            'task_id' => $task->id,
            'user_id' => $userId,
            'action' => $action,
            'old_value' => is_scalar($oldValue) || $oldValue === null
                ? $oldValue
                : json_encode($oldValue),
            'new_value' => is_scalar($newValue) || $newValue === null
                ? $newValue
                : json_encode($newValue),
            'created_at' => now(),
        ]);
    }
}
