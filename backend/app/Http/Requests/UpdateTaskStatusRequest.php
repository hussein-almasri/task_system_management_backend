<?php

namespace App\Http\Requests;

use App\Services\TaskAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTaskStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user) {
            return false;
        }

        $task = $this->route('task');
        app(TaskAccess::class)->ensureViewableTo($user, $task);

        return true;
    }

    public function rules(): array
    {
        return [
            'status' => [
                'required',
                'string',
                Rule::in(['pending', 'in_progress', 'on_hold', 'completed', 'cancelled']),
            ],
        ];
    }
}
