<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DepartmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            // Pre-computed by DepartmentController::departmentCounts():
            // employees_count = users with the `employee` role in this
            // department; tasks_count = tasks excluding soft-deleted ones.
            'employees_count' => (int) ($this->employees_count ?? 0),
            'tasks_count' => (int) ($this->tasks_count ?? 0),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
