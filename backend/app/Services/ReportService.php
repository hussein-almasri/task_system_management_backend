<?php

namespace App\Services;

use App\Models\Department;
use App\Models\Task;
use App\Models\TaskHistory;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReportService
{
    private const STATUSES = ['pending', 'in_progress', 'on_hold', 'completed', 'cancelled'];

    private const PRIORITIES = ['low', 'medium', 'high', 'urgent'];

    public function __construct(private readonly TaskAccess $taskAccess) {}

    public function generate(User $user, array $filters): array
    {
        $this->validateAuthorizedFilters($user, $filters);

        $timezone = config('app.timezone', 'UTC');
        $now = CarbonImmutable::now($timezone);
        $asOfDate = $filters['to'] ?? $now->toDateString();
        $asOfDayStart = $this->dayStart($asOfDate, $timezone);
        $taskQuery = $this->taskQuery($user, $filters);
        $trendRange = $this->trendRange($filters, $now, $timezone);
        $interval = $filters['interval'] ?? 'day';

        $report = [
            'filters_applied' => [
                'from' => $filters['from'] ?? null,
                'to' => $filters['to'] ?? null,
                'department_id' => isset($filters['department_id']) ? (int) $filters['department_id'] : null,
                'employee_id' => isset($filters['employee_id']) ? (int) $filters['employee_id'] : null,
                'status' => $filters['status'] ?? null,
                'priority' => $filters['priority'] ?? null,
                'interval' => $interval,
                'snapshot_range' => isset($filters['from']) || isset($filters['to'])
                    ? 'filtered'
                    : 'all_time',
                'trend_from' => $trendRange['from'],
                'trend_to' => $trendRange['to'],
                'overdue_as_of' => $asOfDate,
                'timezone' => $timezone,
            ],
            'generated_at' => $now->toIso8601String(),
            'overview' => $this->overview(clone $taskQuery, $asOfDayStart),
            'status_distribution' => $this->statusDistribution(clone $taskQuery),
            'priority_distribution' => $this->priorityDistribution(clone $taskQuery),
            'completion_trend' => $this->completionTrend(
                $user,
                $filters,
                $trendRange,
                $interval,
                $timezone,
            ),
            'employee_statistics' => $this->employeeStatistics(
                $user,
                $filters,
                clone $taskQuery,
                $asOfDayStart,
            ),
        ];

        if ($user->role->name !== 'employee') {
            $report['department_statistics'] = $this->departmentStatistics(
                $user,
                $filters,
                clone $taskQuery,
                $asOfDayStart,
            );
        }

        return $report;
    }

    private function validateAuthorizedFilters(User $user, array $filters): void
    {
        $role = $user->role->name;

        if ($role === 'department_manager') {
            if ($user->department_id === null) {
                abort(403, 'A department must be assigned before viewing reports.');
            }

            if (
                isset($filters['department_id'])
                && (int) $filters['department_id'] !== (int) $user->department_id
            ) {
                throw ValidationException::withMessages([
                    'department_id' => ['Managers can only request reports for their own department.'],
                ]);
            }
        }

        if ($role === 'employee') {
            if (array_key_exists('department_id', $filters)) {
                throw ValidationException::withMessages([
                    'department_id' => ['Employees cannot request department reports.'],
                ]);
            }

            if (
                isset($filters['employee_id'])
                && (int) $filters['employee_id'] !== (int) $user->id
            ) {
                throw ValidationException::withMessages([
                    'employee_id' => ['Employees can only request their own statistics.'],
                ]);
            }
        }

        if (! isset($filters['employee_id'])) {
            return;
        }

        $employee = User::query()
            ->whereKey($filters['employee_id'])
            ->whereHas('role', fn (Builder $query) => $query->where('name', 'employee'))
            ->first();

        if ($employee === null) {
            throw ValidationException::withMessages([
                'employee_id' => ['The selected user is not an employee.'],
            ]);
        }

        if (
            isset($filters['department_id'])
            && (int) $employee->department_id !== (int) $filters['department_id']
        ) {
            throw ValidationException::withMessages([
                'employee_id' => ['The selected employee does not belong to the selected department.'],
            ]);
        }

        if (
            $role === 'department_manager'
            && (int) $employee->department_id !== (int) $user->department_id
        ) {
            throw ValidationException::withMessages([
                'employee_id' => ['Managers can only request statistics for employees in their own department.'],
            ]);
        }
    }

    private function taskQuery(
        User $user,
        array $filters,
        bool $applyDateFilters = true,
        bool $applyStatusFilter = true,
    ): Builder {
        $query = $this->taskAccess->scopeViewableTasks(Task::query(), $user);

        if (isset($filters['department_id'])) {
            $query->where('department_id', $filters['department_id']);
        }

        if (isset($filters['employee_id'])) {
            $employeeId = (int) $filters['employee_id'];
            $query->whereHas(
                'taskAssignments',
                fn (Builder $assignments) => $assignments->where('user_id', $employeeId),
            );
        }

        if ($applyStatusFilter && isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (isset($filters['priority'])) {
            $query->where('priority', $filters['priority']);
        }

        if ($applyDateFilters) {
            $this->applyCreatedAtFilters($query, $filters);
        }

        return $query;
    }

    private function applyCreatedAtFilters(Builder $query, array $filters): void
    {
        $timezone = config('app.timezone', 'UTC');

        if (isset($filters['from'])) {
            $query->where(
                'created_at',
                '>=',
                $this->dayStart($filters['from'], $timezone)->utc()->format('Y-m-d H:i:s'),
            );
        }

        if (isset($filters['to'])) {
            $query->where(
                'created_at',
                '<',
                $this->dayStart($filters['to'], $timezone)
                    ->addDay()
                    ->utc()
                    ->format('Y-m-d H:i:s'),
            );
        }
    }

    private function overview(Builder $query, CarbonImmutable $asOfDayStart): array
    {
        $row = $query
            ->selectRaw(
                <<<'SQL'
                    COUNT(*) AS total_tasks,
                    SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed_tasks,
                    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_tasks,
                    SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) AS in_progress_tasks,
                    SUM(CASE WHEN status = 'on_hold' THEN 1 ELSE 0 END) AS on_hold_tasks,
                    SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_tasks,
                    SUM(
                        CASE
                            WHEN due_date IS NOT NULL
                                AND due_date < ?
                                AND status NOT IN ('completed', 'cancelled')
                            THEN 1
                            ELSE 0
                        END
                    ) AS overdue_tasks
                    SQL,
                [$asOfDayStart->format('Y-m-d H:i:s')],
            )
            ->first();

        return [
            'total_tasks' => (int) $row->total_tasks,
            'completed_tasks' => (int) $row->completed_tasks,
            'pending_tasks' => (int) $row->pending_tasks,
            'in_progress_tasks' => (int) $row->in_progress_tasks,
            'on_hold_tasks' => (int) $row->on_hold_tasks,
            'cancelled_tasks' => (int) $row->cancelled_tasks,
            'overdue_tasks' => (int) $row->overdue_tasks,
        ];
    }

    private function statusDistribution(Builder $query): array
    {
        $counts = $query
            ->select('status')
            ->selectRaw('COUNT(*) AS aggregate_count')
            ->groupBy('status')
            ->pluck('aggregate_count', 'status');

        return array_map(
            fn (string $status): array => [
                'status' => $status,
                'count' => (int) ($counts[$status] ?? 0),
            ],
            self::STATUSES,
        );
    }

    private function priorityDistribution(Builder $query): array
    {
        $counts = $query
            ->select('priority')
            ->selectRaw('COUNT(*) AS aggregate_count')
            ->groupBy('priority')
            ->pluck('aggregate_count', 'priority');

        return array_map(
            fn (string $priority): array => [
                'priority' => $priority,
                'count' => (int) ($counts[$priority] ?? 0),
            ],
            self::PRIORITIES,
        );
    }

    private function departmentStatistics(
        User $user,
        array $filters,
        Builder $taskQuery,
        CarbonImmutable $asOfDayStart,
    ): array {
        $departments = Department::query()
            ->when(
                $user->role->name === 'department_manager',
                fn (Builder $query) => $query->whereKey($user->department_id),
            )
            ->when(
                isset($filters['department_id']),
                fn (Builder $query) => $query->whereKey($filters['department_id']),
            )
            ->orderBy('id')
            ->get(['id', 'name']);

        $aggregates = $this->groupedTaskAggregates($taskQuery, 'department_id', $asOfDayStart);

        return $departments->map(function (Department $department) use ($aggregates): array {
            $aggregate = $aggregates->get($department->id);
            $total = (int) ($aggregate->total_tasks ?? 0);
            $cancelled = (int) ($aggregate->cancelled_tasks ?? 0);
            $eligibleTasks = $total - $cancelled;

            return [
                'department_id' => (int) $department->id,
                'department_name' => $department->name,
                'total_tasks' => $total,
                'status_counts' => $this->statusCounts($aggregate),
                'overdue_tasks' => (int) ($aggregate->overdue_tasks ?? 0),
                'completion_rate' => $eligibleTasks > 0
                    ? round(((int) ($aggregate->completed_tasks ?? 0)) / $eligibleTasks * 100, 2)
                    : 0.0,
            ];
        })->all();
    }

    private function employeeStatistics(
        User $user,
        array $filters,
        Builder $taskQuery,
        CarbonImmutable $asOfDayStart,
    ): array {
        $employees = User::query()
            ->whereHas('role', fn (Builder $query) => $query->where('name', 'employee'))
            ->when(
                $user->role->name === 'department_manager' || $user->role->name === 'employee',
                fn (Builder $query) => $query->where('department_id', $user->department_id),
            )
            ->when(
                $user->role->name === 'employee',
                fn (Builder $query) => $query->whereKey($user->id),
            )
            ->when(
                $user->role->name === 'admin' && isset($filters['department_id']),
                fn (Builder $query) => $query->where('department_id', $filters['department_id']),
            )
            ->when(
                isset($filters['employee_id']),
                fn (Builder $query) => $query->whereKey($filters['employee_id']),
            )
            ->orderBy('id')
            ->get(['id', 'name']);

        $employeeIds = $employees->modelKeys();
        $asOf = $asOfDayStart->format('Y-m-d H:i:s');
        $aggregates = DB::table('task_assignments as assignments')
            ->join('tasks', 'tasks.id', '=', 'assignments.task_id')
            ->join('users', 'users.id', '=', 'assignments.user_id')
            ->join('roles', 'roles.id', '=', 'users.role_id')
            ->where('roles.name', 'employee')
            ->whereIn('users.id', $employeeIds)
            ->whereIn('tasks.id', (clone $taskQuery)->select('tasks.id'))
            ->select('users.id as employee_id')
            ->selectRaw(
                <<<'SQL'
                    COUNT(DISTINCT tasks.id) AS assigned_task_count,
                    COUNT(DISTINCT CASE WHEN tasks.status = 'pending' THEN tasks.id END) AS pending_tasks,
                    COUNT(DISTINCT CASE WHEN tasks.status = 'in_progress' THEN tasks.id END) AS in_progress_tasks,
                    COUNT(DISTINCT CASE WHEN tasks.status = 'on_hold' THEN tasks.id END) AS on_hold_tasks,
                    COUNT(DISTINCT CASE WHEN tasks.status = 'completed' THEN tasks.id END) AS completed_tasks,
                    COUNT(DISTINCT CASE WHEN tasks.status = 'cancelled' THEN tasks.id END) AS cancelled_tasks,
                    COUNT(
                        DISTINCT CASE
                            WHEN tasks.due_date IS NOT NULL
                                AND tasks.due_date < ?
                                AND tasks.status NOT IN ('completed', 'cancelled')
                            THEN tasks.id
                        END
                    ) AS overdue_assigned_tasks,
                    COUNT(
                        DISTINCT CASE WHEN assignments.is_responsible = 1 THEN tasks.id END
                    ) AS responsible_task_count
                    SQL,
                [$asOf],
            )
            ->groupBy('users.id')
            ->get()
            ->keyBy('employee_id');

        return $employees->map(function (User $employee) use ($aggregates): array {
            $aggregate = $aggregates->get($employee->id);

            return [
                'employee_id' => (int) $employee->id,
                'employee_name' => $employee->name,
                'assigned_task_count' => (int) ($aggregate->assigned_task_count ?? 0),
                'status_counts' => $this->statusCounts($aggregate),
                'overdue_assigned_tasks' => (int) ($aggregate->overdue_assigned_tasks ?? 0),
                'responsible_task_count' => (int) ($aggregate->responsible_task_count ?? 0),
            ];
        })->all();
    }

    private function groupedTaskAggregates(
        Builder $query,
        string $groupColumn,
        CarbonImmutable $asOfDayStart,
    ): Collection {
        return $query
            ->select($groupColumn)
            ->selectRaw(
                <<<'SQL'
                    COUNT(*) AS total_tasks,
                    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_tasks,
                    SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) AS in_progress_tasks,
                    SUM(CASE WHEN status = 'on_hold' THEN 1 ELSE 0 END) AS on_hold_tasks,
                    SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed_tasks,
                    SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_tasks,
                    SUM(
                        CASE
                            WHEN due_date IS NOT NULL
                                AND due_date < ?
                                AND status NOT IN ('completed', 'cancelled')
                            THEN 1
                            ELSE 0
                        END
                    ) AS overdue_tasks
                    SQL,
                [$asOfDayStart->format('Y-m-d H:i:s')],
            )
            ->groupBy($groupColumn)
            ->get()
            ->keyBy($groupColumn);
    }

    private function statusCounts(?object $aggregate): array
    {
        return [
            'pending' => (int) ($aggregate->pending_tasks ?? 0),
            'in_progress' => (int) ($aggregate->in_progress_tasks ?? 0),
            'on_hold' => (int) ($aggregate->on_hold_tasks ?? 0),
            'completed' => (int) ($aggregate->completed_tasks ?? 0),
            'cancelled' => (int) ($aggregate->cancelled_tasks ?? 0),
        ];
    }

    private function completionTrend(
        User $user,
        array $filters,
        array $range,
        string $interval,
        string $timezone,
    ): array {
        $taskIds = $this->taskQuery($user, $filters, applyDateFilters: false, applyStatusFilter: false)
            ->select('tasks.id');
        $start = $this->dayStart($range['from'], $timezone);
        $endExclusive = $this->dayStart($range['to'], $timezone)->addDay();

        $events = TaskHistory::query()
            ->select(['id', 'task_id', 'action', 'old_value', 'new_value', 'created_at'])
            ->whereIn('task_id', $taskIds)
            ->whereIn('action', ['status_changed', 'task_updated'])
            ->where('created_at', '>=', $start->utc()->format('Y-m-d H:i:s'))
            ->where('created_at', '<', $endExclusive->utc()->format('Y-m-d H:i:s'))
            ->orderBy('id')
            ->get();

        $counts = [];
        $cursor = $this->periodStart($start, $interval);
        $lastPeriod = $this->periodStart($this->dayStart($range['to'], $timezone), $interval);

        while ($cursor <= $lastPeriod) {
            $counts[$this->periodLabel($cursor, $interval)] = 0;
            $cursor = $this->nextPeriod($cursor, $interval);
        }

        foreach ($events as $event) {
            if (! $this->isCompletionTransition($event->action, $event->old_value, $event->new_value)) {
                continue;
            }

            $eventDate = CarbonImmutable::parse($event->created_at, $timezone);
            $period = $this->periodLabel($this->periodStart($eventDate, $interval), $interval);
            $counts[$period] = ($counts[$period] ?? 0) + 1;
        }

        $trend = [];
        foreach ($counts as $period => $count) {
            $trend[] = [
                'period' => $period,
                'completion_count' => (int) $count,
            ];
        }

        return $trend;
    }

    private function isCompletionTransition(string $action, ?string $oldValue, ?string $newValue): bool
    {
        if ($action === 'status_changed') {
            return $newValue === 'completed'
                && $oldValue !== null
                && $oldValue !== 'completed';
        }

        if ($action !== 'task_updated') {
            return false;
        }

        $old = json_decode($oldValue ?? '', true);
        $new = json_decode($newValue ?? '', true);

        return is_array($old)
            && is_array($new)
            && array_key_exists('status', $old)
            && array_key_exists('status', $new)
            && $new['status'] === 'completed'
            && $old['status'] !== 'completed';
    }

    private function trendRange(array $filters, CarbonImmutable $now, string $timezone): array
    {
        if (! isset($filters['from']) && ! isset($filters['to'])) {
            return [
                'from' => $now->subDays(29)->toDateString(),
                'to' => $now->toDateString(),
            ];
        }

        $to = $filters['to'] ?? $now->toDateString();
        $from = $filters['from']
            ?? $this->dayStart($to, $timezone)->subDays(29)->toDateString();

        if ($from > $to && ! isset($filters['to'])) {
            $to = $from;
        }

        return ['from' => $from, 'to' => $to];
    }

    private function dayStart(string $date, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::parse($date, $timezone)->startOfDay();
    }

    private function periodStart(CarbonImmutable $date, string $interval): CarbonImmutable
    {
        return match ($interval) {
            'week' => $date->startOfWeek(CarbonImmutable::MONDAY),
            'month' => $date->startOfMonth(),
            default => $date->startOfDay(),
        };
    }

    private function nextPeriod(CarbonImmutable $date, string $interval): CarbonImmutable
    {
        return match ($interval) {
            'week' => $date->addWeek(),
            'month' => $date->addMonth(),
            default => $date->addDay(),
        };
    }

    private function periodLabel(CarbonImmutable $date, string $interval): string
    {
        return match ($interval) {
            'week' => $date->format('o-\WW'),
            'month' => $date->format('Y-m'),
            default => $date->format('Y-m-d'),
        };
    }
}
