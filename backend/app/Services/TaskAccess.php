<?php

namespace App\Services;

use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class TaskAccess
{
    public function scopeViewableTasks(Builder $query, User $user): Builder
    {
        if ($user->role->name === 'admin') {
            return $query;
        }

        if ($user->role->name === 'department_manager') {
            return $query
                ->whereNotNull('department_id')
                ->where('department_id', $user->department_id);
        }

        if ($user->role->name === 'employee') {
            return $query
                ->whereNotNull('department_id')
                ->where('department_id', $user->department_id)
                ->whereHas('taskAssignments', fn ($assignments) => $assignments->where('user_id', $user->id));
        }

        abort(404);
    }

    public function ensureViewableTo(User $user, Task $task): void
    {
        if ($user->role->name === 'admin') {
            return;
        }

        if (
            $user->role->name === 'department_manager'
            && $user->department_id !== null
            && (int) $task->department_id === (int) $user->department_id
        ) {
            return;
        }

        if (
            $user->role->name === 'employee'
            && $user->department_id !== null
            && (int) $task->department_id === (int) $user->department_id
            && $task->taskAssignments()->where('user_id', $user->id)->exists()
        ) {
            return;
        }

        abort(404);
    }

    public function ensureManageableBy(User $user, Task $task): void
    {
        if ($user->role->name === 'admin') {
            return;
        }

        if (
            $user->role->name === 'department_manager'
            && $user->department_id !== null
            && (int) $task->department_id === (int) $user->department_id
        ) {
            return;
        }

        abort(404);
    }
}
