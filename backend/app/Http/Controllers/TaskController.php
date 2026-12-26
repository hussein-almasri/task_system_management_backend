<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTaskRequest;
use App\Http\Requests\UpdateTaskRequest;
use App\Http\Requests\UpdateTaskStatusRequest;
use App\Http\Resources\TaskHistoryResource;
use App\Http\Resources\TaskResource;
use App\Http\Resources\TaskTrashResource;
use App\Models\Task;
use App\Models\TaskArchive;
use App\Services\NotificationService;
use App\Services\TaskAccess;
use App\Services\TaskArchiveService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TaskController extends Controller
{
    public function __construct(
        private readonly TaskAccess $taskAccess,
        private readonly NotificationService $notificationService,
        private readonly TaskArchiveService $archiveService,
    ) {}

    public function trash(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $filterRules = [
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];

        if ($request->filled('status')) {
            $filterRules['status'] = [
                'string',
                Rule::in(['pending', 'in_progress', 'on_hold', 'completed', 'cancelled']),
            ];
        }

        if ($request->filled('priority')) {
            $filterRules['priority'] = [
                'string',
                Rule::in(['low', 'medium', 'high', 'urgent']),
            ];
        }

        if ($request->filled('search')) {
            $filterRules['search'] = ['string', 'max:255'];
        }

        if ($request->filled('department_id')) {
            $filterRules['department_id'] = $user->role->name === 'admin'
                ? ['integer', 'exists:department,id']
                : ['prohibited'];
        }

        $filters = $request->validate($filterRules);
        $query = $this->taskAccess
            ->scopeViewableTasks(Task::withTrashed(), $user)
            ->whereNotNull('deleted_at')
            ->with(['creator:id,name', 'department:id,name', 'assignments.user:id,name,email']);

        foreach (['status', 'priority', 'department_id'] as $field) {
            if (array_key_exists($field, $filters)) {
                $query->where($field, $filters[$field]);
            }
        }

        if (array_key_exists('search', $filters)) {
            $search = $filters['search'];
            $query->where(function ($tasks) use ($search): void {
                $tasks
                    ->where('title', 'LIKE', '%'.$search.'%')
                    ->orWhere('description', 'LIKE', '%'.$search.'%');
            });
        }

        return TaskTrashResource::collection(
            $query->orderBy('id')->paginate($filters['per_page'] ?? 15),
        );
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $filterRules = [
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];

        if ($request->filled('status')) {
            $filterRules['status'] = [
                'string',
                Rule::in(['pending', 'in_progress', 'on_hold', 'completed', 'cancelled']),
            ];
        }

        if ($request->filled('priority')) {
            $filterRules['priority'] = [
                'string',
                Rule::in(['low', 'medium', 'high', 'urgent']),
            ];
        }

        if ($request->filled('search')) {
            $filterRules['search'] = ['string', 'max:255'];
        }

        if ($request->filled('department_id')) {
            $filterRules['department_id'] = $user->role->name === 'admin'
                ? ['integer', 'exists:department,id']
                : ['prohibited'];
        }

        if ($request->filled('assigned_to')) {
            $filterRules['assigned_to'] = ['required', 'integer', 'exists:users,id'];
        }

        if ($request->filled('overdue')) {
            $filterRules['overdue'] = ['required', 'string', Rule::in(['true', 'false', '1', '0', 1, 0, true, false])];
        }

        if ($request->filled('sort_by')) {
            $filterRules['sort_by'] = ['string', Rule::in(['created_at', 'due_date', 'priority', 'status', 'title'])];
        }

        if ($request->filled('sort_direction')) {
            $filterRules['sort_direction'] = ['string', Rule::in(['asc', 'desc'])];
        }

        $filters = $request->validate($filterRules);
        $query = $this->taskAccess
            ->scopeViewableTasks(Task::query(), $user)
            ->with(['creator:id,name', 'department:id,name']);

        if (array_key_exists('status', $filters)) {
            $query->where('status', $filters['status']);
        }

        if (array_key_exists('priority', $filters)) {
            $query->where('priority', $filters['priority']);
        }

        if (array_key_exists('department_id', $filters)) {
            $query->where('department_id', $filters['department_id']);
        }

        if (array_key_exists('assigned_to', $filters)) {
            $query->whereHas('taskAssignments', fn ($assignments) => $assignments->where('user_id', $filters['assigned_to']));
        }

        if (array_key_exists('overdue', $filters)) {
            $today = now()->startOfDay();
            $nonOverdueStatuses = ['completed', 'cancelled'];
            $isOverdue = filter_var($filters['overdue'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($isOverdue === true) {
                // Overdue: due_date before today AND status not completed/cancelled.
                // Null due dates are not overdue (NULL comparison is not true).
                $query->where('due_date', '<', $today)
                    ->whereNotIn('status', $nonOverdueStatuses);
            } else {
                // Not overdue: due_date is null, or due_date >= today,
                // or status is completed/cancelled.
                $query->where(function ($q) use ($today, $nonOverdueStatuses) {
                    $q->whereNull('due_date')
                        ->orWhere('due_date', '>=', $today)
                        ->orWhereIn('status', $nonOverdueStatuses);
                });
            }
        }

        if (array_key_exists('search', $filters)) {
            $search = $filters['search'];
            $query->where(function ($tasks) use ($search): void {
                $tasks
                    ->where('title', 'LIKE', '%'.$search.'%')
                    ->orWhere('description', 'LIKE', '%'.$search.'%');
            });
        }

        $perPage = $filters['per_page'] ?? 15;
        $sortBy = $filters['sort_by'] ?? 'created_at';
        $sortDirection = $filters['sort_direction'] ?? 'desc';

        // Apply sorting before pagination. The allowlist in validation prevents
        // arbitrary column injection.
        $query->orderBy($sortBy, $sortDirection);

        $appends = [];
        foreach (['status', 'priority', 'department_id', 'search', 'assigned_to', 'overdue', 'sort_by', 'sort_direction'] as $field) {
            if (array_key_exists($field, $filters) && $filters[$field] !== null && $filters[$field] !== '') {
                $appends[$field] = $filters[$field];
            }
        }

        return TaskResource::collection(
            $query->paginate($perPage)->appends($appends),
        );
    }

    public function upcoming(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();

        $startOfToday = now()->startOfDay();
        $endOfDayThree = now()->addDays(3)->endOfDay();

        $query = $this->taskAccess
            ->scopeViewableTasks(Task::query(), $user)
            // Scope to tasks assigned to the authenticated user. whereHas uses an
            // EXISTS subquery, so it cannot multiply rows even when a task has
            // multiple assignments for the same user.
            ->whereHas('taskAssignments', fn ($assignments) => $assignments->where('user_id', $user->id))
            ->whereIn('status', ['pending', 'in_progress', 'on_hold'])
            ->whereBetween('due_date', [$startOfToday, $endOfDayThree])
            ->with(['creator:id,name', 'department:id,name', 'assignments.user:id,name,email'])
            ->orderBy('due_date', 'asc')
            ->distinct();

        return TaskResource::collection($query->get());
    }

    public function store(StoreTaskRequest $request): TaskResource
    {
        $task = DB::transaction(function () use ($request): Task {
            $validated = $request->validated();
            $user = $request->user();
            $task = new Task;
            $task->title = $validated['title'];
            $task->description = $validated['description'];
            $task->created_by = $user->id;
            $task->department_id = $user->role->name === 'department_manager'
                ? $user->department_id
                : $validated['department_id'];

            foreach (['status', 'priority', 'due_date'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $task->{$field} = $validated[$field];
                }
            }

            $task->save();

            return $task->refresh()->load(['creator:id,name', 'department:id,name']);
        });

        return new TaskResource($task);
    }

    public function show(Request $request, Task $task): TaskResource
    {
        $this->taskAccess->ensureViewableTo($request->user(), $task);
        $task
            ->load([
                'creator:id,name',
                'department:id,name',
                'assignments.user:id,name,email',
            ])
            ->loadCount(['comments', 'attachments']);

        return new TaskResource($task);
    }

    public function history(Request $request, Task $task): AnonymousResourceCollection
    {
        $this->taskAccess->ensureViewableTo($request->user(), $task);

        return TaskHistoryResource::collection($task->histories()->with('user:id,name')->latest('id')->get());
    }

    public function update(UpdateTaskRequest $request, Task $task): TaskResource
    {
        $task = DB::transaction(function () use ($request, $task): Task {
            $task = Task::query()
                ->whereKey($task->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $user = $request->user();
            $this->taskAccess->ensureManageableBy($user, $task);
            $validated = $request->validated();

            if (array_key_exists('status', $validated)) {
                $this->ensureAllowedStatusTransition($task->status, $validated['status']);
            }

            foreach (['title', 'description', 'status', 'priority', 'due_date'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $task->{$field} = $validated[$field];
                }
            }

            if ($user->role->name === 'admin' && array_key_exists('department_id', $validated)) {
                $task->department_id = (int) $validated['department_id'];
            }

            $task->save();

            return $task->load(['creator:id,name', 'department:id,name']);
        });

        return new TaskResource($task);
    }

    public function updateStatus(UpdateTaskStatusRequest $request, Task $task): TaskResource
    {
        $user = $request->user();
        $task = DB::transaction(function () use ($request, $task, $user): Task {
            $task = Task::query()
                ->whereKey($task->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $this->taskAccess->ensureViewableTo($user, $task);

            $oldStatus = $task->status;
            $newStatus = $request->validated('status');
            $this->ensureAllowedStatusTransition($oldStatus, $newStatus);

            $task->status = $newStatus;
            $task->save();

            $recipientIds = $task->taskAssignments()->pluck('user_id')->all();
            $recipientIds[] = $task->created_by;
            $this->notificationService->notifyRecipients(
                $task,
                $user->id,
                $recipientIds,
                'task_status_changed',
                'Task status changed',
                'Task status changed from '.$oldStatus.' to '.$newStatus.'.',
            );

            return $task->load(['creator:id,name', 'department:id,name']);
        });

        return new TaskResource($task);
    }

    public function destroy(Request $request, Task $task): Response
    {
        DB::transaction(function () use ($request, $task): void {
            $task = Task::query()
                ->whereKey($task->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $this->taskAccess->ensureManageableBy($request->user(), $task);
            $task->delete();
        });

        return response()->noContent();
    }

    public function restore(Request $request, int $task): TaskResource
    {
        $restoredTask = DB::transaction(function () use ($request, $task): Task {
            $taskModel = Task::withTrashed()
                ->whereKey($task)
                ->lockForUpdate()
                ->firstOrFail();
            $user = $request->user();
            $this->taskAccess->ensureManageableBy($user, $taskModel);

            if (TaskArchive::query()->where('source_task_id', $taskModel->id)->exists()) {
                abort(404);
            }

            if (! $taskModel->trashed()) {
                throw ValidationException::withMessages([
                    'task' => ['Only soft-deleted tasks can be restored.'],
                ]);
            }

            $deletedAt = $taskModel->deleted_at?->toDateTimeString();

            if (! $taskModel->restore()) {
                throw ValidationException::withMessages([
                    'task' => ['The task could not be restored.'],
                ]);
            }

            return $taskModel->load(['creator:id,name', 'department:id,name']);
        }, 3);

        return new TaskResource($restoredTask);
    }

    public function forceArchive(Request $request, int $task): JsonResponse
    {
        $archive = $this->archiveService->archiveDeletedTask($task, $request->user());

        return response()->json([
            'message' => 'Task archived successfully.',
            'data' => [
                'archive_id' => $archive->id,
                'archived_at' => $archive->archived_at,
            ],
        ]);
    }

    private function ensureAllowedStatusTransition(string $oldStatus, string $newStatus): void
    {
        if ($newStatus === $oldStatus) {
            throw ValidationException::withMessages([
                'status' => ['The task is already in this status.'],
            ]);
        }

        $allowedTransitions = [
            'pending' => ['in_progress', 'on_hold', 'cancelled'],
            'in_progress' => ['on_hold', 'completed', 'cancelled', 'pending'],
            'on_hold' => ['in_progress', 'cancelled', 'pending'],
            'completed' => ['in_progress', 'pending'],
            'cancelled' => ['pending', 'in_progress'],
        ];

        if (! in_array($newStatus, $allowedTransitions[$oldStatus] ?? [], true)) {
            throw ValidationException::withMessages([
                'status' => ['This status transition is not allowed.'],
            ]);
        }
    }
}
