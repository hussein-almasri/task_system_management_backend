<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTaskCommentRequest;
use App\Http\Resources\TaskCommentResource;
use App\Models\Task;
use App\Services\TaskAccess;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\JsonResponse;

class TaskCommentController extends Controller
{
    public function __construct(
        private readonly TaskAccess $taskAccess,
        private readonly NotificationService $notificationService,
    ) {}

    public function index(Request $request, Task $task): AnonymousResourceCollection
    {
        $this->taskAccess->ensureViewableTo($request->user(), $task);

        $comments = $task->comments()
            ->with('user:id,name,role_id', 'user.role:id,name')
            ->orderBy('id')
            ->get();

        return TaskCommentResource::collection($comments);
    }

    public function store(StoreTaskCommentRequest $request, Task $task): JsonResponse
    {
        $comment = $task->comments()->create([
            'user_id' => $request->user()->id,
            'comment' => $request->validated('comment'),
        ]);
        $comment->load('user:id,name,role_id', 'user.role:id,name');

        $recipientIds = $task->taskAssignments()->pluck('user_id')->all();
        $recipientIds[] = $task->created_by;
        $this->notificationService->notifyRecipients(
            $task,
            $request->user()->id,
            $recipientIds,
            'task_comment_added',
            'New task comment',
            'A new comment was added to '.$task->title.'.',
        );

        return (new TaskCommentResource($comment))
            ->response()
            ->setStatusCode(201);
    }
}
