<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TaskArchiveAttachmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source_attachment_id' => $this->source_attachment_id,
            'source_task_id' => $this->source_task_id,
            'source_user_id' => $this->source_user_id,
            'uploader' => [
                'name' => $this->uploader_name,
                'email' => $this->uploader_email,
                'role' => $this->uploader_role,
            ],
            'file_name' => $this->file_name,
            'file_type' => $this->file_type,
            'file_size' => $this->file_size,
            'attachment_created_at' => $this->attachment_created_at,
            'cleanup_status' => $this->cleanup_status,
            'cleanup_attempts' => $this->cleanup_attempts,
            'cleanup_attempted_at' => $this->cleanup_attempted_at,
            'cleanup_completed_at' => $this->cleanup_completed_at,
        ];
    }
}
