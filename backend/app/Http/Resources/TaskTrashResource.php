<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TaskTrashResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $responsibleAssignment = $this->assignments
            ->first(fn ($assignment): bool => (bool) $assignment->is_responsible);
        $responsibleUser = $responsibleAssignment?->user;

        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'status' => $this->status,
            'priority' => $this->priority,
            'due_date' => $this->due_date,
            'created_by' => $this->created_by,
            'department_id' => $this->department_id,
            'creator' => $this->whenLoaded('creator', fn () => $this->creator === null ? null : [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
            ]),
            'department' => $this->whenLoaded('department', fn () => $this->department === null ? null : [
                'id' => $this->department->id,
                'name' => $this->department->name,
            ]),
            'assignments' => TaskAssignmentResource::collection($this->whenLoaded('assignments')),
            'responsible_assignee' => $this->whenLoaded('assignments', fn () => $responsibleUser === null ? null : [
                'id' => $responsibleUser->id,
                'name' => $responsibleUser->name,
                'email' => $responsibleUser->email,
            ]),
            'deleted_at' => $this->deleted_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
