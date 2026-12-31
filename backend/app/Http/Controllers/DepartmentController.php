<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDepartmentRequest;
use App\Http\Requests\UpdateDepartmentRequest;
use App\Http\Resources\DepartmentResource;
use App\Models\Department;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class DepartmentController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return DepartmentResource::collection(
            Department::query()
                ->withCount($this->departmentCounts())
                ->orderBy('id')
                ->get(),
        );
    }

    public function store(StoreDepartmentRequest $request): DepartmentResource
    {
        $department = Department::create($request->validated());

        return new DepartmentResource($department->loadCount($this->departmentCounts()));
    }

    public function show(Department $department): DepartmentResource
    {
        return new DepartmentResource($department->loadCount($this->departmentCounts()));
    }

    public function update(UpdateDepartmentRequest $request, Department $department): DepartmentResource
    {
        $department->fill($request->validated());
        $department->save();

        return new DepartmentResource($department->loadCount($this->departmentCounts()));
    }

    public function destroy(Department $department): JsonResponse
    {
        $employeeCount = $department->users()->count();
        $taskCount = $department->tasks()->count();

        $blockingReasons = [];
        if ($employeeCount > 0) {
            $blockingReasons[] = "Cannot delete: {$employeeCount} employee(s) are assigned to this department.";
        }
        if ($taskCount > 0) {
            $blockingReasons[] = "Cannot delete: {$taskCount} task(s) are assigned to this department.";
        }

        if (! empty($blockingReasons)) {
            return response()->json([
                'message' => 'This department cannot be deleted because it contains associated records.',
                'errors' => $blockingReasons,
            ], 409);
        }

        $department->delete();

        return response()->json([
            'message' => 'Department deleted successfully.',
        ]);
    }

    /**
     * Aggregate counts serialized by DepartmentResource.
     *
     * `employees_count` only counts users whose role is `employee`, matching
     * the rest of the system (department managers and admins assigned to the
     * department are excluded), while `tasks_count` automatically excludes
     * soft-deleted tasks through the Task model's global scope. Both are
     * computed as subqueries, so listing departments stays a fixed number of
     * queries instead of an N+1.
     *
     * @return array<int, string|\Closure>
     */
    private function departmentCounts(): array
    {
        return [
            'users as employees_count' => fn ($query) => $query->whereHas(
                'role',
                fn ($roleQuery) => $roleQuery->where('name', 'employee'),
            ),
            'tasks as tasks_count',
        ];
    }
}
