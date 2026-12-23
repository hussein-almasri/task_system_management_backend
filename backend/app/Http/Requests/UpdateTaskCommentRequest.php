<?php

namespace App\Http\Requests;

use App\Models\Task;
use App\Services\TaskAccess;
use Illuminate\Foundation\Http\FormRequest;

class UpdateTaskCommentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user) {
            return false;
        }

        /** @var Task $task */
        $task = $this->route('task');
        app(TaskAccess::class)->ensureViewableTo($user, $task);

        return true;
    }

    public function rules(): array
    {
        return [
            'comment' => ['required', 'string', 'max:2000'],
        ];
    }
}
