<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TaskArchiveHistoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source_history_id' => $this->source_history_id,
            'source_task_id' => $this->source_task_id,
            'sequence' => $this->sequence,
            'source_user_id' => $this->source_user_id,
            'actor' => [
                'name' => $this->actor_name,
                'email' => $this->actor_email,
                'role' => $this->actor_role,
            ],
            'action' => $this->action,
            'old_value' => $this->old_value,
            'new_value' => $this->new_value,
            'event_created_at' => $this->event_created_at,
        ];
    }
}
