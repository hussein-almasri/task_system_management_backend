<?php

namespace App\Http\Controllers;

use App\Http\Resources\TaskArchiveResource;
use App\Models\TaskArchive;
use App\Services\TaskArchiveAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class TaskArchiveController extends Controller
{
    public function __construct(
        private readonly TaskArchiveAccess $archiveAccess,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $filterRules = [
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];

        if ($request->filled('search')) {
            $filterRules['search'] = ['string', 'max:255'];
        }

        if ($request->filled('status')) {
            $filterRules['status'] = [
                'string',
                Rule::in(['pending', 'in_progress', 'on_hold', 'completed', 'cancelled']),
            ];
        }

        if ($request->filled('priority')) {
            $filterRules['priority'] = [
                'string',
                Rule::in(['low', 'medium', 'high', 'urgent']),
            ];
        }

        if ($request->filled('source_department_id')) {
            $filterRules['source_department_id'] = $request->user()->role->name === 'admin'
                ? ['integer', 'min:1']
                : ['prohibited'];
        }

        $filters = $request->validate($filterRules);
        $query = $this->archiveAccess->scopeViewableArchives(
            TaskArchive::query(),
            $request->user(),
        );

        foreach (['status', 'priority', 'source_department_id'] as $field) {
            if (array_key_exists($field, $filters)) {
                $query->where($field, $filters[$field]);
            }
        }

        if (array_key_exists('search', $filters)) {
            $query->where('title', 'LIKE', '%'.$filters['search'].'%');
        }

        return TaskArchiveResource::collection(
            $query
                ->orderByDesc('archived_at')
                ->orderByDesc('id')
                ->paginate($filters['per_page'] ?? 15),
        );
    }

    public function show(Request $request, int $archive): TaskArchiveResource
    {
        $archiveModel = $this->archiveAccess
            ->scopeViewableArchives(TaskArchive::query(), $request->user())
            ->whereKey($archive)
            ->firstOrFail();

        $archiveModel->load([
            'history' => fn ($query) => $query->orderBy('sequence')->orderBy('id'),
            'assignments' => fn ($query) => $query->orderBy('id'),
            'comments' => fn ($query) => $query->orderBy('id'),
            'attachments' => fn ($query) => $query->orderBy('id'),
        ]);

        return new TaskArchiveResource($archiveModel);
    }
}
