<?php

namespace App\Http\Controllers;

use App\Services\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReportController extends Controller
{
    public function index(Request $request, ReportService $reportService): JsonResponse
    {
        $allowedFilters = [
            'from',
            'to',
            'department_id',
            'employee_id',
            'status',
            'priority',
            'interval',
        ];
        $unknownFilters = array_diff(array_keys($request->query()), $allowedFilters);

        if ($unknownFilters !== []) {
            throw ValidationException::withMessages([
                reset($unknownFilters) => ['This report filter is not supported.'],
            ]);
        }

        $filters = $request->validate([
            'from' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'department_id' => ['sometimes', 'required', 'integer', 'min:1', 'exists:department,id'],
            'employee_id' => ['sometimes', 'required', 'integer', 'min:1', 'exists:users,id'],
            'status' => [
                'sometimes',
                'required',
                'string',
                Rule::in(['pending', 'in_progress', 'on_hold', 'completed', 'cancelled']),
            ],
            'priority' => [
                'sometimes',
                'required',
                'string',
                Rule::in(['low', 'medium', 'high', 'urgent']),
            ],
            'interval' => ['sometimes', 'required', 'string', Rule::in(['day', 'week', 'month'])],
        ]);

        if (
            isset($filters['from'], $filters['to'])
            && $filters['from'] > $filters['to']
        ) {
            throw ValidationException::withMessages([
                'from' => ['The from date must be on or before the to date.'],
            ]);
        }

        return response()->json([
            'data' => $reportService->generate($request->user(), $filters),
        ]);
    }
}
