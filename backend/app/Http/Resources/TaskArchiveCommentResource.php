<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TaskArchiveCommentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source_comment_id' => $this->source_comment_id,
            'source_task_id' => $this->source_task_id,
            'source_user_id' => $this->source_user_id,
            'author' => [
                'name' => $this->author_name,
                'email' => $this->author_email,
                'role' => $this->author_role,
            ],
            'comment' => $this->comment,
            'comment_created_at' => $this->comment_created_at,
            'comment_updated_at' => $this->comment_updated_at,
            'comment_deleted_at' => $this->comment_deleted_at,
        ];
    }
}
