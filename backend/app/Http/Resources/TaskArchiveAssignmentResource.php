<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TaskArchiveAssignmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source_assignment_id' => $this->source_assignment_id,
            'source_task_id' => $this->source_task_id,
            'source_user_id' => $this->source_user_id,
            'assignee' => [
                'name' => $this->assignee_name,
                'email' => $this->assignee_email,
                'role' => $this->assignee_role,
            ],
            'is_responsible' => $this->is_responsible,
            'assigned_at' => $this->assigned_at,
        ];
    }
}
