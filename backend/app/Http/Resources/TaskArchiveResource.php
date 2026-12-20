<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TaskArchiveResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source_task_id' => $this->source_task_id,
            'title' => $this->title,
            'description' => $this->description,
            'status' => $this->status,
            'priority' => $this->priority,
            'due_date' => $this->due_date,
            'source_created_by' => $this->source_created_by,
            'creator' => [
                'name' => $this->creator_name,
                'email' => $this->creator_email,
                'role' => $this->creator_role,
            ],
            'source_department_id' => $this->source_department_id,
            'department_name' => $this->department_name,
            'task_created_at' => $this->task_created_at,
            'task_updated_at' => $this->task_updated_at,
            'task_deleted_at' => $this->task_deleted_at,
            'archiver_user_id' => $this->archiver_user_id,
            'archiver' => [
                'name' => $this->archiver_name,
                'email' => $this->archiver_email,
                'role' => $this->archiver_role,
            ],
            'archived_at' => $this->archived_at,
            'history' => TaskArchiveHistoryResource::collection($this->whenLoaded('history')),
            'assignments' => TaskArchiveAssignmentResource::collection($this->whenLoaded('assignments')),
            'comments' => TaskArchiveCommentResource::collection($this->whenLoaded('comments')),
            'attachments' => TaskArchiveAttachmentResource::collection($this->whenLoaded('attachments')),
        ];
    }
}
