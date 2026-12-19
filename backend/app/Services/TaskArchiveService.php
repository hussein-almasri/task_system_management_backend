<?php

namespace App\Services;

use App\Models\Department;
use App\Models\Task;
use App\Models\TaskArchive;
use App\Models\TaskArchiveAttachment;
use App\Models\TaskAssignment;
use App\Models\TaskAttachment;
use App\Models\TaskComment;
use App\Models\TaskHistory;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class TaskArchiveService
{
    public function __construct(
        private readonly TaskAccess $taskAccess,
        private readonly TaskArchiveAccess $archiveAccess,
    ) {}

    public function archiveDeletedTask(int $sourceTaskId, User $archiver): TaskArchive
    {
        try {
            return DB::transaction(function () use ($sourceTaskId, $archiver): TaskArchive {
                $task = Task::withTrashed()
                    ->whereKey($sourceTaskId)
                    ->lockForUpdate()
                    ->first();

                if ($task === null) {
                    return $this->findExistingArchive($sourceTaskId, $archiver);
                }

                if ($task->trashed()) {
                    $existingArchive = TaskArchive::query()
                        ->where('source_task_id', $sourceTaskId)
                        ->first();

                    if ($existingArchive !== null) {
                        $this->archiveAccess->ensureViewableTo($archiver, $existingArchive);

                        return $existingArchive;
                    }
                }

                $this->taskAccess->ensureManageableBy($archiver, $task);

                if (! $task->trashed()) {
                    throw ValidationException::withMessages([
                        'task' => ['Only soft-deleted tasks can be archived.'],
                    ]);
                }

                $histories = TaskHistory::query()
                    ->where('task_id', $sourceTaskId)
                    ->orderByRaw('CASE WHEN created_at IS NULL THEN 1 ELSE 0 END')
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->get();
                $assignments = TaskAssignment::query()
                    ->where('task_id', $sourceTaskId)
                    ->orderBy('id')
                    ->get();
                $comments = TaskComment::withTrashed()
                    ->where('task_id', $sourceTaskId)
                    ->orderBy('id')
                    ->get();
                $attachments = TaskAttachment::query()
                    ->where('task_id', $sourceTaskId)
                    ->orderBy('id')
                    ->get();

                $identities = $this->loadIdentitySnapshots(
                    collect([$task->created_by, $archiver->getKey()])
                        ->merge($histories->pluck('user_id'))
                        ->merge($assignments->pluck('user_id'))
                        ->merge($comments->pluck('user_id'))
                        ->merge($attachments->pluck('user_id'))
                        ->filter(fn ($id): bool => $id !== null)
                        ->unique()
                        ->values(),
                );

                $creator = $this->identitySnapshot($task->created_by, $identities);
                $archiverIdentity = $this->identitySnapshot($archiver->getKey(), $identities);
                $archive = TaskArchive::query()->create([
                    'source_task_id' => $task->id,
                    'title' => $task->getRawOriginal('title'),
                    'description' => $task->getRawOriginal('description'),
                    'status' => $task->getRawOriginal('status'),
                    'priority' => $task->getRawOriginal('priority'),
                    'due_date' => $task->getRawOriginal('due_date'),
                    'source_created_by' => $task->created_by,
                    'creator_name' => $creator['name'],
                    'creator_email' => $creator['email'],
                    'creator_role' => $creator['role'],
                    'source_department_id' => $task->department_id,
                    'department_name' => Department::query()
                        ->whereKey($task->department_id)
                        ->value('name'),
                    'task_created_at' => $task->getRawOriginal('created_at'),
                    'task_updated_at' => $task->getRawOriginal('updated_at'),
                    'task_deleted_at' => $task->getRawOriginal('deleted_at'),
                    'archiver_user_id' => $archiver->getKey(),
                    'archiver_name' => $archiverIdentity['name'],
                    'archiver_email' => $archiverIdentity['email'],
                    'archiver_role' => $archiverIdentity['role'],
                    'archived_at' => now(),
                ]);

                $this->archiveHistory($archive, $histories, $identities);
                $this->archiveAssignments($archive, $assignments, $identities);
                $this->archiveComments($archive, $comments, $identities);
                $this->archiveAttachments($archive, $attachments, $identities);

                DB::table('task_assignments')->where('task_id', $sourceTaskId)->delete();
                DB::table('task_comments')->where('task_id', $sourceTaskId)->delete();
                DB::table('notifications')->where('task_id', $sourceTaskId)->delete();
                DB::table('task_attachments')->where('task_id', $sourceTaskId)->delete();
                DB::table('task_history')->where('task_id', $sourceTaskId)->delete();

                if (! $task->forceDelete()) {
                    throw new RuntimeException('The soft-deleted task could not be permanently removed.');
                }

                return $archive;
            }, 3);
        } catch (QueryException $exception) {
            if (! $this->isSourceTaskUniqueViolation($exception)) {
                throw $exception;
            }

            return $this->findExistingArchive($sourceTaskId, $archiver);
        }
    }

    private function findExistingArchive(int $sourceTaskId, User $archiver): TaskArchive
    {
        $archive = TaskArchive::query()
            ->where('source_task_id', $sourceTaskId)
            ->first();

        if ($archive === null) {
            abort(404);
        }

        $this->archiveAccess->ensureViewableTo($archiver, $archive);

        return $archive;
    }

    private function loadIdentitySnapshots(Collection $userIds): array
    {
        if ($userIds->isEmpty()) {
            return [];
        }

        return User::query()
            ->with('role:id,name')
            ->whereIn('id', $userIds->all())
            ->get()
            ->keyBy('id')
            ->map(fn (User $user): array => [
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role?->name,
            ])
            ->all();
    }

    private function identitySnapshot(int|string|null $userId, array $identities): array
    {
        $snapshot = $userId === null ? null : ($identities[$userId] ?? null);

        return [
            'name' => $snapshot['name'] ?? null,
            'email' => $snapshot['email'] ?? null,
            'role' => $snapshot['role'] ?? null,
        ];
    }

    private function archiveHistory(TaskArchive $archive, Collection $histories, array $identities): void
    {
        foreach ($histories as $sequence => $history) {
            $actor = $this->identitySnapshot($history->user_id, $identities);
            $archive->history()->create([
                'source_history_id' => $history->id,
                'source_task_id' => $history->task_id,
                'sequence' => $sequence + 1,
                'source_user_id' => $history->user_id,
                'actor_name' => $actor['name'],
                'actor_email' => $actor['email'],
                'actor_role' => $actor['role'],
                'action' => $history->action,
                'old_value' => $history->old_value,
                'new_value' => $history->new_value,
                'event_created_at' => $history->getRawOriginal('created_at'),
            ]);
        }
    }

    private function archiveAssignments(TaskArchive $archive, Collection $assignments, array $identities): void
    {
        foreach ($assignments as $assignment) {
            $assignee = $this->identitySnapshot($assignment->user_id, $identities);
            $archive->assignments()->create([
                'source_assignment_id' => $assignment->id,
                'source_task_id' => $assignment->task_id,
                'source_user_id' => $assignment->user_id,
                'assignee_name' => $assignee['name'],
                'assignee_email' => $assignee['email'],
                'assignee_role' => $assignee['role'],
                'is_responsible' => $assignment->is_responsible,
                'assigned_at' => $assignment->getRawOriginal('assigned_at'),
            ]);
        }
    }

    private function archiveComments(TaskArchive $archive, Collection $comments, array $identities): void
    {
        foreach ($comments as $comment) {
            $author = $this->identitySnapshot($comment->user_id, $identities);
            $archive->comments()->create([
                'source_comment_id' => $comment->id,
                'source_task_id' => $comment->task_id,
                'source_user_id' => $comment->user_id,
                'author_name' => $author['name'],
                'author_email' => $author['email'],
                'author_role' => $author['role'],
                'comment' => $comment->comment,
                'comment_created_at' => $comment->getRawOriginal('created_at'),
                'comment_updated_at' => $comment->getRawOriginal('updated_at'),
                'comment_deleted_at' => $comment->getRawOriginal('deleted_at'),
            ]);
        }
    }

    private function archiveAttachments(TaskArchive $archive, Collection $attachments, array $identities): void
    {
        foreach ($attachments as $attachment) {
            $uploader = $this->identitySnapshot($attachment->user_id, $identities);
            $archive->attachments()->create([
                'source_attachment_id' => $attachment->id,
                'source_task_id' => $attachment->task_id,
                'source_user_id' => $attachment->user_id,
                'uploader_name' => $uploader['name'],
                'uploader_email' => $uploader['email'],
                'uploader_role' => $uploader['role'],
                'file_name' => $attachment->file_name,
                'file_path' => $attachment->file_path,
                'file_type' => $attachment->file_type,
                'file_size' => $attachment->file_size,
                'attachment_created_at' => $attachment->getRawOriginal('created_at'),
                'cleanup_status' => TaskArchiveAttachment::CLEANUP_PENDING,
                'cleanup_attempts' => 0,
            ]);
        }
    }

    private function isSourceTaskUniqueViolation(QueryException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'task_archives.source_task_id')
            || str_contains($message, 'task_archives_source_task_id_unique');
    }
}
