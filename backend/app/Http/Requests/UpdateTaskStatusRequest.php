<?php

namespace App\Http\Requests;

use App\Models\Task;
use App\Services\TaskAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateTaskStatusRequest extends FormRequest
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
            'status' => [
                'required',
                'string',
                Rule::in(['pending', 'in_progress', 'on_hold', 'completed', 'cancelled']),
            ],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('status')) {
                    return;
                }

                /** @var Task $task */
                $task = $this->route('task');
                $currentStatus = $task->status;
                $newStatus = $this->string('status')->toString();

                if ($newStatus === $currentStatus) {
                    $validator->errors()->add('status', 'The task is already in this status.');

                    return;
                }

                $allowedTransitions = [
                    'pending' => ['in_progress', 'on_hold', 'cancelled'],
                    'in_progress' => ['on_hold', 'completed', 'cancelled', 'pending'],
                    'on_hold' => ['in_progress', 'cancelled', 'pending'],
                    'completed' => ['in_progress', 'pending'],
                    'cancelled' => ['pending', 'in_progress'],
                ];

                if (! in_array($newStatus, $allowedTransitions[$currentStatus] ?? [], true)) {
                    $validator->errors()->add('status', 'This status transition is not allowed.');
                }
            },
        ];
    }
}
