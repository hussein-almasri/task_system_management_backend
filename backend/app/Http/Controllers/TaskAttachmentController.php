<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTaskAttachmentRequest;
use App\Http\Resources\TaskAttachmentResource;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Services\TaskAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class TaskAttachmentController extends Controller
{
    public function __construct(private readonly TaskAccess $taskAccess) {}

    public function index(Request $request, Task $task): AnonymousResourceCollection
    {
        $this->taskAccess->ensureViewableTo($request->user(), $task);

        $attachments = $task->attachments()
            ->with('uploader:id,name')
            ->latest('id')
            ->get();

        return TaskAttachmentResource::collection($attachments);
    }

    public function store(StoreTaskAttachmentRequest $request, Task $task): JsonResponse
    {
        $file = $request->file('file');
        $extension = $file->getClientOriginalExtension();
        $storedName = Str::uuid()->toString().($extension !== '' ? '.'.$extension : '');
        $disk = Storage::disk('local');
        $filePath = $disk->putFileAs(
            'task-attachments/'.$task->id,
            $file,
            $storedName,
        );

        if (! $filePath) {
            abort(500, 'The attachment could not be stored.');
        }

        try {
            $attachment = DB::transaction(fn () => TaskAttachment::query()->create([
                'task_id' => $task->id,
                'uploaded_by' => $request->user()->id,
                'file_path' => $filePath,
                'file_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType(),
                'file_size' => $file->getSize(),
            ]));
        } catch (Throwable $exception) {
            try {
                if (! $disk->delete($filePath)) {
                    Log::error('Failed to remove a task attachment after its database write failed.', [
                        'task_id' => $task->id,
                    ]);
                }
            } catch (Throwable $cleanupException) {
                Log::error('Failed to remove a task attachment after its database write failed.', [
                    'task_id' => $task->id,
                    'exception' => $cleanupException,
                ]);
            }

            throw $exception;
        }

        $attachment->load('uploader:id,name');

        return (new TaskAttachmentResource($attachment))
            ->response()
            ->setStatusCode(201);
    }

    public function download(Request $request, Task $task, TaskAttachment $attachment): StreamedResponse
    {
        $this->taskAccess->ensureViewableTo($request->user(), $task);

        if ((int) $attachment->task_id !== (int) $task->id) {
            abort(404);
        }

        $disk = Storage::disk('local');
        if (! $disk->exists($attachment->file_path)) {
            abort(404);
        }

        return $disk->download($attachment->file_path, $attachment->file_name);
    }
}
