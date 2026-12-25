<?php

namespace App\Http\Controllers;

use App\Http\Requests\AssignTaskUsersRequest;
use App\Http\Resources\TaskAssignmentResource;
use App\Models\Task;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\TaskAccess;
use App\Services\TaskHistoryLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TaskAssignmentController extends Controller
{
    public function __construct(
        private readonly TaskAccess $taskAccess,
        private readonly TaskHistoryLogger $historyLogger,
        private readonly NotificationService $notificationService,
    ) {}

    public function index(Request $request, Task $task): AnonymousResourceCollection
    {
        $this->taskAccess->ensureViewableTo($request->user(), $task);

        return TaskAssignmentResource::collection($this->assignedEmployees($task));
    }

    public function store(AssignTaskUsersRequest $request, Task $task): AnonymousResourceCollection
    {
        $user = $request->user();
        $userIds = array_map('intval', $request->validated('user_ids'));
        $responsibleUserId = (int) $request->validated('responsible_user_id');

        $assignments = DB::transaction(function () use ($task, $user, $userIds, $responsibleUserId) {
            $task = Task::query()
                ->whereKey($task->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $actor = User::query()
                ->with('role:id,name')
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($actor->status !== 'active') {
                abort(403, 'Your account is inactive.');
            }

            if (! in_array($actor->role?->name, ['admin', 'department_manager'], true)) {
                abort(403, 'You do not have permission to assign task users.');
            }

            $this->taskAccess->ensureManageableBy($actor, $task);

            $selectedUsers = User::query()
                ->with('role:id,name')
                ->whereIn('id', $userIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($selectedUsers->count() !== count($userIds)) {
                throw ValidationException::withMessages([
                    'user_ids' => ['One or more selected users no longer exist.'],
                ]);
            }

            foreach ($selectedUsers as $selectedUser) {
                if (
                    $selectedUser->status !== 'active'
                    || $selectedUser->role?->name !== 'employee'
                    || $selectedUser->department_id === null
                ) {
                    throw ValidationException::withMessages([
                        'user_ids' => ['Only active employees with a department can be assigned to tasks.'],
                    ]);
                }

                if (
                    $actor->role->name === 'department_manager'
                    && (int) $selectedUser->department_id !== (int) $task->department_id
                ) {
                    throw ValidationException::withMessages([
                        'user_ids' => ['Managers can only assign employees from their own department.'],
                    ]);
                }
            }

            $existingAssignments = $task->taskAssignments()
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('user_id');

            $previousResponsibleId = $existingAssignments
                ->first(fn ($assignment) => $assignment->is_responsible === true || (bool) $assignment->is_responsible)
                ?->user_id;

            foreach ($existingAssignments as $assignment) {
                $isResponsible = (int) $assignment->user_id === $responsibleUserId;

                if ($assignment->is_responsible !== $isResponsible) {
                    $assignment->is_responsible = $isResponsible;
                    $assignment->save();
                }
            }

            foreach ($userIds as $userId) {
                if ($existingAssignments->has($userId)) {
                    continue;
                }

                $task->taskAssignments()->create([
                    'user_id' => $userId,
                    'is_responsible' => $userId === $responsibleUserId,
                ]);

                $assignedUser = $selectedUsers->firstWhere('id', $userId);
                $this->historyLogger->record(
                    $task,
                    $actor->id,
                    'employee_assigned',
                    null,
                    [
                        'user_id' => $userId,
                        'name' => $assignedUser?->name,
                        'email' => $assignedUser?->email,
                    ],
                );

                $this->notificationService->notifyRecipients(
                    $task,
                    $actor->id,
                    [$userId],
                    'task_assigned',
                    'Task assigned',
                    'You have been assigned to '.$task->title.'.',
                );
            }

            if (
                $previousResponsibleId === null
                || (int) $previousResponsibleId !== $responsibleUserId
            ) {
                $this->historyLogger->record(
                    $task,
                    $actor->id,
                    'responsible_changed',
                    $previousResponsibleId,
                    $responsibleUserId,
                );
            }

            return $this->assignedEmployees($task);
        });

        return TaskAssignmentResource::collection($assignments);
    }

    public function destroy(Request $request, Task $task, User $user): AnonymousResourceCollection
    {
        $actor = $request->user();

        if ($actor->status !== 'active') {
            abort(403, 'Your account is inactive.');
        }

        if (! in_array($actor->role?->name, ['admin', 'department_manager'], true)) {
            abort(403, 'You do not have permission to manage task assignments.');
        }

        $this->taskAccess->ensureManageableBy($actor, $task);

        $assignment = $task->taskAssignments()
            ->where('user_id', $user->id)
            ->first();

        if ($assignment === null) {
            abort(404, 'The specified user is not assigned to this task.');
        }

        $assignments = DB::transaction(function () use ($task, $user, $assignment, $actor): Collection {
            $wasResponsible = (bool) $assignment->is_responsible;

            $remainingResponsibleCount = $task->taskAssignments()
                ->where('is_responsible', true)
                ->where('user_id', '!=', $user->id)
                ->count();

            if ($wasResponsible && $remainingResponsibleCount === 0) {
                throw ValidationException::withMessages([
                    'user' => ['Cannot remove the only responsible assignee. Assign another responsible user first.'],
                ]);
            }

            $assignment->delete();

            $this->historyLogger->record(
                $task,
                $actor->id,
                'employee_removed',
                [
                    'user_id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'is_responsible' => $wasResponsible,
                ],
                null,
            );

            $this->notificationService->notifyRecipients(
                $task,
                $actor->id,
                [$task->created_by],
                'task_assignment_removed',
                'Task assignment removed',
                'You have been removed from '.$task->title.'.',
            );

            return $this->assignedEmployees($task);
        });

        return TaskAssignmentResource::collection($assignments);
    }

    private function assignedEmployees(Task $task): Collection
    {
        return $task->taskAssignments()
            ->whereHas('user.role', fn ($query) => $query->where('name', 'employee'))
            ->with('user:id,name,email')
            ->orderBy('id')
            ->get();
    }
}
