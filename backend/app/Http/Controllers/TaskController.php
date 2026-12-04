<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTaskRequest;
use App\Http\Requests\UpdateTaskRequest;
use App\Http\Requests\UpdateTaskStatusRequest;
use App\Http\Resources\TaskHistoryResource;
use App\Http\Resources\TaskResource;
use App\Models\Task;
use App\Services\TaskAccess;
use App\Services\TaskHistoryLogger;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class TaskController extends Controller
{
    public function __construct(
        private readonly TaskAccess $taskAccess,
        private readonly TaskHistoryLogger $historyLogger,
        private readonly NotificationService $notificationService,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $query = Task::query()->with(['creator:id,name', 'department:id,name']);

        if ($user->role->name === 'department_manager') {
            $query
                ->whereNotNull('department_id')
                ->where('department_id', $user->department_id);
        } elseif ($user->role->name === 'employee') {
            $query
                ->whereNotNull('department_id')
                ->where('department_id', $user->department_id)
                ->whereHas('taskAssignments', fn ($assignments) => $assignments->where('user_id', $user->id));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('priority')) {
            $query->where('priority', $request->query('priority'));
        }

        if ($user->role->name === 'admin' && $request->filled('department_id')) {
            $query->where('department_id', $request->query('department_id'));
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(function ($tasks) use ($search): void {
                $tasks
                    ->where('title', 'LIKE', '%'.$search.'%')
                    ->orWhere('description', 'LIKE', '%'.$search.'%');
            });
        }

        return TaskResource::collection($query->orderBy('id')->get());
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
            $this->historyLogger->record(
                $task,
                $user->id,
                'task_created',
                null,
                [
                    'title' => $task->title,
                    'status' => $task->status,
                    'priority' => $task->priority,
                    'department_id' => $task->department_id,
                ],
            );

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
            $user = $request->user();
            $this->taskAccess->ensureManageableBy($user, $task);
            $validated = $request->validated();

            $fields = ['title', 'description', 'status', 'priority', 'due_date', 'department_id'];
            $oldValues = [];
            foreach ($fields as $field) {
                if (array_key_exists($field, $validated) || ($field === 'department_id' && $user->role->name === 'admin')) {
                    $oldValues[$field] = $task->{$field};
                }
            }

            foreach (['title', 'description', 'status', 'priority', 'due_date'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $task->{$field} = $validated[$field];
                }
            }

            if ($user->role->name === 'admin' && array_key_exists('department_id', $validated)) {
                $task->department_id = (int) $validated['department_id'];
            }

            $changed = [];
            foreach ($fields as $field) {
                if (array_key_exists($field, $oldValues) && $task->isDirty($field)) {
                    $changed[$field] = [
                        'old' => $oldValues[$field],
                        'new' => $task->{$field},
                    ];
                }
            }

            $task->save();

            if ($changed !== []) {
                $oldValue = [];
                $newValue = [];
                foreach ($changed as $field => $values) {
                    $oldValue[$field] = $values['old'];
                    $newValue[$field] = $values['new'];
                }
                $this->historyLogger->record($task, $user->id, 'task_updated', $oldValue, $newValue);
            }

            return $task->load(['creator:id,name', 'department:id,name']);
        });

        return new TaskResource($task);
    }

    public function updateStatus(UpdateTaskStatusRequest $request, Task $task): TaskResource
    {
        $task = DB::transaction(function () use ($request, $task): Task {
            $oldStatus = $task->status;
            $newStatus = $request->validated('status');
            $task->status = $newStatus;
            $task->save();
            $this->historyLogger->record($task, $request->user()->id, 'status_changed', $oldStatus, $newStatus);

            $recipientIds = $task->taskAssignments()->pluck('user_id')->all();
            $recipientIds[] = $task->created_by;
            $this->notificationService->notifyRecipients(
                $task,
                $request->user()->id,
                $recipientIds,
                'task_status_changed',
                'Task status changed',
                'Task status changed from '.$oldStatus.' to '.$newStatus.'.',
            );

            return $task->load(['creator:id,name', 'department:id,name']);
        });

        return new TaskResource($task);
    }

    public function destroy(Request $request, Task $task): Response|JsonResponse
    {
        $this->taskAccess->ensureManageableBy($request->user(), $task);

        $deleted = DB::transaction(function () use ($task): bool {
            $task = Task::query()->whereKey($task->getKey())->lockForUpdate()->firstOrFail();

            if (
                $task->taskAssignments()->exists()
                || $task->histories()->exists()
                || $task->notifications()->exists()
                || $task->comments()->exists()
                || $task->attachments()->exists()
            ) {
                return false;
            }

            $task->delete();

            return true;
        });

        if (! $deleted) {
            return response()->json([
                'message' => 'The task cannot be deleted while related records exist.',
            ], Response::HTTP_CONFLICT);
        }

        return response()->noContent();
    }
}
