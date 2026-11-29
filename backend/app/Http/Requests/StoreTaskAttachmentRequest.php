<?php

namespace App\Http\Requests;

use App\Models\Task;
use App\Services\TaskAccess;
use Illuminate\Foundation\Http\FormRequest;

class StoreTaskAttachmentRequest extends FormRequest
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
            'file' => [
                'required',
                'file',
                'max:10240',
                'mimes:pdf,doc,docx,xls,xlsx,csv,txt,png,jpg,jpeg,webp,zip',
            ],
        ];
    }
}
