<?php

namespace App\Services;

use App\Models\TaskArchive;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class TaskArchiveAccess
{
    public function scopeViewableArchives(Builder $query, User $user): Builder
    {
        $role = $user->role?->name;

        if ($role === 'admin') {
            return $query;
        }

        if ($role === 'department_manager' && $user->department_id !== null) {
            return $query->where('source_department_id', $user->department_id);
        }

        if ($role === 'department_manager' || $role === 'employee') {
            return $query->whereRaw('1 = 0');
        }

        abort(404);
    }

    public function ensureViewableTo(User $user, TaskArchive $archive): void
    {
        $role = $user->role?->name;

        if ($role === 'admin') {
            return;
        }

        if (
            $role === 'department_manager'
            && $user->department_id !== null
            && (int) $archive->source_department_id === (int) $user->department_id
        ) {
            return;
        }

        abort(404);
    }
}
