<?php

namespace App\Policies;

use App\Models\TaskComment;
use App\Models\User;
use App\Models\Role;

class CommentPolicy
{
    /**
     * Determine whether the user can view any comments.
     */
    public function viewAny(User $user): bool
    {
        return in_array($user->role->name, [Role::ADMIN, Role::DEPARTMENT_MANAGER, Role::EMPLOYEE]);
    }

    /**
     * Determine whether the user can view the comment.
     */
    public function view(User $user, TaskComment $comment): bool
    {
        return $this->canViewTask($user, $comment->task);
    }

    /**
     * Determine whether the user can create comments.
     */
    public function create(User $user): bool
    {
        return in_array($user->role->name, [Role::ADMIN, Role::DEPARTMENT_MANAGER, Role::EMPLOYEE]);
    }

    /**
     * Determine whether the user can update the comment.
     */
    public function update(User $user, TaskComment $comment): bool
    {
        $role = $user->role->name;

        if ($role === Role::ADMIN) {
            return true;
        }

        // Comment author can update their own comment
        return $comment->user_id === $user->id;
    }

    /**
     * Determine whether the user can delete the comment.
     */
    public function delete(User $user, TaskComment $comment): bool
    {
        $role = $user->role->name;

        if ($role === Role::ADMIN) {
            return true;
        }

        // Comment author can delete their own comment
        return $comment->user_id === $user->id;
    }

    /**
     * Check if user can view the task associated with the comment.
     */
    protected function canViewTask(User $user, \App\Models\Task $task): bool
    {
        $role = $user->role->name;

        if ($role === Role::ADMIN) {
            return true;
        }

        if ($role === Role::DEPARTMENT_MANAGER) {
            return $task->department_id === $user->department_id;
        }

        return $task->created_by === $user->id
            || $task->taskAssignments()->where('user_id', $user->id)->exists();
    }
}
