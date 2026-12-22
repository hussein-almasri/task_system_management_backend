<?php

namespace App\Policies;

use App\Models\Task;
use App\Models\User;
use App\Models\Role;

class TaskPolicy
{
    /**
     * Determine whether the user can view any tasks.
     */
    public function viewAny(User $user): bool
    {
        return in_array($user->role->name, [Role::ADMIN, Role::DEPARTMENT_MANAGER, Role::EMPLOYEE]);
    }

    /**
     * Determine whether the user can view the task.
     */
    public function view(User $user, Task $task): bool
    {
        $role = $user->role->name;

        if ($role === Role::ADMIN) {
            return true;
        }

        if ($role === Role::DEPARTMENT_MANAGER) {
            return $task->department_id === $user->department_id;
        }

        // Employee can view tasks assigned to them in their department
        return $task->created_by === $user->id
            || $task->taskAssignments()->where('user_id', $user->id)->exists();
    }

    /**
     * Determine whether the user can create tasks.
     */
    public function create(User $user): bool
    {
        return in_array($user->role->name, [Role::ADMIN, Role::DEPARTMENT_MANAGER]);
    }

    /**
     * Determine whether the user can update the task.
     */
    public function update(User $user, Task $task): bool
    {
        $role = $user->role->name;

        if ($role === Role::ADMIN) {
            return true;
        }

        if ($role === Role::DEPARTMENT_MANAGER) {
            return $task->department_id === $user->department_id;
        }

        return false;
    }

    /**
     * Determine whether the user can delete the task.
     */
    public function delete(User $user, Task $task): bool
    {
        return $this->update($user, $task);
    }

    /**
     * Determine whether the user can restore the task.
     */
    public function restore(User $user, Task $task): bool
    {
        return $this->update($user, $task);
    }

    /**
     * Determine whether the user can permanently delete the task.
     */
    public function forceDelete(User $user, Task $task): bool
    {
        return $this->update($user, $task);
    }

    /**
     * Determine whether the user can update the task status.
     */
    public function updateStatus(User $user, Task $task): bool
    {
        $role = $user->role->name;

        if ($role === Role::ADMIN) {
            return true;
        }

        if ($role === Role::DEPARTMENT_MANAGER) {
            return $task->department_id === $user->department_id;
        }

        // Employee can update status of tasks assigned to them
        return $task->created_by === $user->id
            || $task->taskAssignments()->where('user_id', $user->id)->exists();
    }

    /**
     * Determine whether the user can assign users to the task.
     */
    public function assign(User $user): bool
    {
        return in_array($user->role->name, [Role::ADMIN, Role::DEPARTMENT_MANAGER]);
    }
}
