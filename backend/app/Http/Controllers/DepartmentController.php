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
                ->withCount(['users', 'tasks'])
                ->orderBy('id')
                ->get(),
        );
    }

    public function store(StoreDepartmentRequest $request): DepartmentResource
    {
        $department = Department::create($request->validated());

        return new DepartmentResource($department->loadCount(['users', 'tasks']));
    }

    public function show(Department $department): DepartmentResource
    {
        return new DepartmentResource($department->loadCount(['users', 'tasks']));
    }

    public function update(UpdateDepartmentRequest $request, Department $department): DepartmentResource
    {
        $department->fill($request->validated());
        $department->save();

        return new DepartmentResource($department->loadCount(['users', 'tasks']));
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
}
