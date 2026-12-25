<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskHistory;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReportsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        $schema = Schema::connection('sqlite');

        $schema->create('roles', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name')->unique();
            $table->string('description')->nullable();
            $table->timestamps();
        });

        $schema->create('department', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name')->unique();
            $table->string('description')->nullable();
            $table->timestamps();
        });

        $schema->create('users', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('status', 20)->default('active');
            $table->unsignedInteger('role_id');
            $table->unsignedInteger('department_id')->nullable();
            $table->timestamps();
            $table->foreign('role_id')->references('id')->on('roles')->restrictOnDelete();
            $table->foreign('department_id')->references('id')->on('department')->restrictOnDelete();
        });

        $schema->create('tasks', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title');
            $table->text('description');
            $table->string('status', 20)->default('pending');
            $table->string('priority', 20)->default('medium');
            $table->dateTime('due_date')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('created_by');
            $table->unsignedInteger('department_id');
            $table->timestamps();
            $table->softDeletes();
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('department_id')->references('id')->on('department')->restrictOnDelete();
        });

        $schema->create('task_history', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('task_id');
            $table->unsignedInteger('user_id');
            $table->string('action', 100);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
        });

        $schema->create('task_assignments', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('task_id');
            $table->unsignedInteger('user_id');
            $table->boolean('is_responsible')->default(false);
            $table->timestamp('assigned_at')->nullable()->useCurrent();
            $table->unique(['task_id', 'user_id']);
            $table->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
        });

        Carbon::setTestNow(Carbon::parse('2026-12-17 16:44:50', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_admin_can_access_company_wide_reports(): void
    {
        $firstDepartment = $this->createDepartment('Operations');
        $secondDepartment = $this->createDepartment('Finance');
        $admin = $this->createUser('admin', null, 'Admin');
        $firstEmployee = $this->createUser('employee', $firstDepartment, 'Employee One');
        $secondEmployee = $this->createUser('employee', $secondDepartment, 'Employee Two');

        $firstTask = $this->createTask($admin, $firstDepartment);
        $secondTask = $this->createTask($admin, $secondDepartment);
        $this->assign($firstTask, $firstEmployee, true);
        $this->assign($secondTask, $secondEmployee);

        $response = $this->getReport($admin);

        $response
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'filters_applied',
                    'generated_at',
                    'overview' => [
                        'total_tasks',
                        'completed_tasks',
                        'pending_tasks',
                        'in_progress_tasks',
                        'on_hold_tasks',
                        'cancelled_tasks',
                        'overdue_tasks',
                    ],
                    'status_distribution',
                    'priority_distribution',
                    'completion_trend',
                    'department_statistics',
                    'employee_statistics',
                ],
            ])
            ->assertJsonPath('data.overview.total_tasks', 2)
            ->assertJsonCount(2, 'data.department_statistics')
            ->assertJsonCount(2, 'data.employee_statistics')
            ->assertJsonPath('data.employee_statistics.0.assigned_task_count', 1)
            ->assertJsonPath('data.employee_statistics.0.responsible_task_count', 1);
    }

    public function test_admin_department_and_employee_filters_work_and_reject_mismatches(): void
    {
        $operations = $this->createDepartment('Operations');
        $finance = $this->createDepartment('Finance');
        $admin = $this->createUser('admin', null, 'Admin');
        $operationsEmployee = $this->createUser('employee', $operations, 'Operations Employee');
        $financeEmployee = $this->createUser('employee', $finance, 'Finance Employee');
        $operationsTask = $this->createTask($admin, $operations);
        $financeTask = $this->createTask($admin, $finance);
        $this->assign($operationsTask, $operationsEmployee);
        $this->assign($financeTask, $financeEmployee);

        $this->getReport($admin, [
            'department_id' => $operations->id,
            'employee_id' => $operationsEmployee->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.overview.total_tasks', 1)
            ->assertJsonCount(1, 'data.department_statistics')
            ->assertJsonCount(1, 'data.employee_statistics')
            ->assertJsonPath('data.employee_statistics.0.employee_id', $operationsEmployee->id);

        $this->getReport($admin, [
            'department_id' => $operations->id,
            'employee_id' => $financeEmployee->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('employee_id');

        $this->getReport($admin, ['employee_id' => $admin->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('employee_id');
    }

    public function test_manager_is_restricted_to_own_department_and_rejects_other_department_filters(): void
    {
        $ownDepartment = $this->createDepartment('Operations');
        $otherDepartment = $this->createDepartment('Finance');
        $manager = $this->createUser('department_manager', $ownDepartment, 'Manager');
        $ownEmployee = $this->createUser('employee', $ownDepartment, 'Own Employee');
        $otherEmployee = $this->createUser('employee', $otherDepartment, 'Other Employee');
        $this->createTask($manager, $ownDepartment);
        $this->createTask($manager, $otherDepartment);

        $this->getReport($manager)
            ->assertOk()
            ->assertJsonPath('data.overview.total_tasks', 1)
            ->assertJsonCount(1, 'data.department_statistics')
            ->assertJsonPath('data.department_statistics.0.department_id', $ownDepartment->id)
            ->assertJsonCount(1, 'data.employee_statistics')
            ->assertJsonPath('data.employee_statistics.0.employee_id', $ownEmployee->id);

        $this->getReport($manager, ['department_id' => $otherDepartment->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');

        $this->getReport($manager, ['employee_id' => $otherEmployee->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('employee_id');
    }

    public function test_employee_receives_only_assigned_task_statistics_without_department_breakdown(): void
    {
        $department = $this->createDepartment('Operations');
        $otherDepartment = $this->createDepartment('Finance');
        $employee = $this->createUser('employee', $department, 'Employee');
        $otherEmployee = $this->createUser('employee', $department, 'Other Employee');
        $admin = $this->createUser('admin', null, 'Admin');
        $assignedTask = $this->createTask($admin, $department);
        $completedAssignedTask = $this->createTask($admin, $department, [
            'status' => 'completed',
            'due_date' => '2026-12-16 00:00:00',
        ]);
        $otherAssignedTask = $this->createTask($admin, $department);
        $crossDepartmentTask = $this->createTask($admin, $otherDepartment);
        $assignedTask->due_date = '2026-12-16 00:00:00';
        $assignedTask->save();
        $this->assign($assignedTask, $employee, true);
        $this->assign($completedAssignedTask, $employee);
        $this->assign($otherAssignedTask, $otherEmployee);
        $this->assign($crossDepartmentTask, $employee);

        $response = $this->getReport($employee, ['employee_id' => $employee->id]);

        $response
            ->assertOk()
            ->assertJsonPath('data.overview.total_tasks', 2)
            ->assertJsonPath('data.overview.overdue_tasks', 1)
            ->assertJsonMissingPath('data.department_statistics')
            ->assertJsonCount(1, 'data.employee_statistics')
            ->assertJsonPath('data.employee_statistics.0.employee_id', $employee->id)
            ->assertJsonPath('data.employee_statistics.0.assigned_task_count', 2)
            ->assertJsonPath('data.employee_statistics.0.status_counts.pending', 1)
            ->assertJsonPath('data.employee_statistics.0.status_counts.completed', 1)
            ->assertJsonPath('data.employee_statistics.0.overdue_assigned_tasks', 1)
            ->assertJsonPath('data.employee_statistics.0.responsible_task_count', 1);
    }

    public function test_employee_cannot_request_another_employee_or_department_data(): void
    {
        $department = $this->createDepartment('Operations');
        $employee = $this->createUser('employee', $department, 'Employee');
        $otherEmployee = $this->createUser('employee', $department, 'Other Employee');

        $this->getReport($employee, ['employee_id' => $otherEmployee->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('employee_id');

        $this->getReport($employee, ['department_id' => $department->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');
    }

    public function test_soft_deleted_tasks_are_excluded_from_all_aggregates(): void
    {
        $department = $this->createDepartment('Operations');
        $admin = $this->createUser('admin', null, 'Admin');
        $employee = $this->createUser('employee', $department, 'Employee');
        $activeTask = $this->createTask($admin, $department);
        $deletedTask = $this->createTask($admin, $department, ['status' => 'completed']);
        $this->assign($activeTask, $employee);
        $this->assign($deletedTask, $employee);
        $deletedTask->delete();

        $this->getReport($admin)
            ->assertOk()
            ->assertJsonPath('data.overview.total_tasks', 1)
            ->assertJsonPath('data.overview.completed_tasks', 0)
            ->assertJsonPath('data.department_statistics.0.total_tasks', 1)
            ->assertJsonPath('data.employee_statistics.0.assigned_task_count', 1);
    }

    public function test_status_and_priority_distributions_include_zero_count_values(): void
    {
        $department = $this->createDepartment('Operations');
        $admin = $this->createUser('admin', null, 'Admin');
        $this->createTask($admin, $department, ['status' => 'pending', 'priority' => 'urgent']);
        $this->createTask($admin, $department, ['status' => 'completed', 'priority' => 'low']);
        $this->createTask($admin, $department, ['status' => 'cancelled', 'priority' => 'high']);

        $this->getReport($admin)
            ->assertOk()
            ->assertJsonPath('data.overview.total_tasks', 3)
            ->assertJsonPath('data.status_distribution.0.status', 'pending')
            ->assertJsonPath('data.status_distribution.0.count', 1)
            ->assertJsonPath('data.status_distribution.1.count', 0)
            ->assertJsonPath('data.status_distribution.3.count', 1)
            ->assertJsonPath('data.status_distribution.4.count', 1)
            ->assertJsonPath('data.priority_distribution.0.count', 1)
            ->assertJsonPath('data.priority_distribution.1.count', 0)
            ->assertJsonPath('data.priority_distribution.2.count', 1)
            ->assertJsonPath('data.priority_distribution.3.count', 1);

        $this->getReport($admin, [
            'status' => 'pending',
            'priority' => 'urgent',
        ])
            ->assertOk()
            ->assertJsonPath('data.overview.total_tasks', 1)
            ->assertJsonPath('data.status_distribution.0.count', 1)
            ->assertJsonPath('data.status_distribution.3.count', 0)
            ->assertJsonPath('data.priority_distribution.3.count', 1);
    }

    public function test_department_statistics_calculate_rate_and_status_counts(): void
    {
        $department = $this->createDepartment('Operations');
        $admin = $this->createUser('admin', null, 'Admin');
        $this->createTask($admin, $department, ['status' => 'completed']);
        $this->createTask($admin, $department, ['status' => 'completed']);
        $this->createTask($admin, $department, [
            'status' => 'pending',
            'due_date' => '2026-12-16 00:00:00',
        ]);
        $this->createTask($admin, $department, ['status' => 'cancelled']);

        $this->getReport($admin)
            ->assertOk()
            ->assertJsonPath('data.department_statistics.0.total_tasks', 4)
            ->assertJsonPath('data.department_statistics.0.status_counts.completed', 2)
            ->assertJsonPath('data.department_statistics.0.status_counts.pending', 1)
            ->assertJsonPath('data.department_statistics.0.status_counts.cancelled', 1)
            ->assertJsonPath('data.department_statistics.0.overdue_tasks', 1)
            ->assertJsonPath('data.department_statistics.0.completion_rate', 66.67);
    }

    public function test_overdue_uses_selected_calendar_day_and_excludes_completed_and_cancelled_tasks(): void
    {
        $department = $this->createDepartment('Operations');
        $admin = $this->createUser('admin', null, 'Admin');
        $this->createTask($admin, $department, [
            'status' => 'pending',
            'due_date' => '2026-12-16 23:59:59',
        ]);
        $this->createTask($admin, $department, [
            'status' => 'in_progress',
            'due_date' => '2026-12-16 12:00:00',
        ]);
        $this->createTask($admin, $department, [
            'status' => 'pending',
            'due_date' => '2026-12-17 00:00:00',
        ]);
        $this->createTask($admin, $department, [
            'status' => 'completed',
            'due_date' => '2026-12-16 12:00:00',
        ]);
        $this->createTask($admin, $department, [
            'status' => 'cancelled',
            'due_date' => '2026-12-16 12:00:00',
        ]);

        $this->getReport($admin, ['to' => '2026-12-17'])
            ->assertOk()
            ->assertJsonPath('data.filters_applied.overdue_as_of', '2026-12-17')
            ->assertJsonPath('data.overview.overdue_tasks', 2)
            ->assertJsonPath('data.overview.completed_tasks', 1)
            ->assertJsonPath('data.overview.cancelled_tasks', 1);
    }

    public function test_completion_trend_counts_scalar_and_json_transitions_once(): void
    {
        $department = $this->createDepartment('Operations');
        $admin = $this->createUser('admin', null, 'Admin');
        $scalarTask = $this->createTask($admin, $department, ['status' => 'completed']);
        $jsonTask = $this->createTask($admin, $department, ['status' => 'completed']);
        $alreadyCompletedTask = $this->createTask($admin, $department, ['status' => 'completed']);
        $this->createHistory(
            $scalarTask,
            $admin,
            'status_changed',
            'in_progress',
            'completed',
            '2026-12-16 09:00:00',
        );
        $this->createHistory(
            $jsonTask,
            $admin,
            'task_updated',
            json_encode(['status' => 'pending']),
            json_encode(['status' => 'completed', 'priority' => 'high']),
            '2026-12-17 10:00:00',
        );
        $this->createHistory(
            $alreadyCompletedTask,
            $admin,
            'status_changed',
            'completed',
            'completed',
            '2026-12-17 11:00:00',
        );
        $this->createHistory(
            $alreadyCompletedTask,
            $admin,
            'task_updated',
            json_encode(['status' => 'completed']),
            json_encode(['status' => 'completed']),
            '2026-12-17 12:00:00',
        );

        $this->getReport($admin, [
            'from' => '2026-12-16',
            'to' => '2026-12-17',
        ])
            ->assertOk()
            ->assertJsonCount(2, 'data.completion_trend')
            ->assertJsonPath('data.completion_trend.0.period', '2026-12-16')
            ->assertJsonPath('data.completion_trend.0.completion_count', 1)
            ->assertJsonPath('data.completion_trend.1.period', '2026-12-17')
            ->assertJsonPath('data.completion_trend.1.completion_count', 1);
    }

    public function test_task_created_as_completed_is_not_counted_as_a_transition(): void
    {
        $department = $this->createDepartment('Operations');
        $admin = $this->createUser('admin', null, 'Admin');
        $task = $this->createTask($admin, $department, ['status' => 'completed']);
        $this->createHistory(
            $task,
            $admin,
            'task_created',
            null,
            json_encode(['status' => 'completed']),
            '2026-12-17 09:00:00',
        );

        $this->getReport($admin, [
            'from' => '2026-12-17',
            'to' => '2026-12-17',
        ])
            ->assertOk()
            ->assertJsonPath('data.completion_trend.0.completion_count', 0);
    }

    public function test_empty_history_returns_zero_filled_default_trend(): void
    {
        $department = $this->createDepartment('Operations');
        $admin = $this->createUser('admin', null, 'Admin');
        $this->createTask($admin, $department);

        $response = $this->getReport($admin);

        $response
            ->assertOk()
            ->assertJsonCount(30, 'data.completion_trend')
            ->assertJsonPath('data.completion_trend.0.period', '2026-11-18')
            ->assertJsonPath('data.completion_trend.0.completion_count', 0)
            ->assertJsonPath('data.completion_trend.29.period', '2026-12-17')
            ->assertJsonPath('data.completion_trend.29.completion_count', 0);
    }

    public function test_week_and_month_intervals_group_completion_events(): void
    {
        $department = $this->createDepartment('Operations');
        $admin = $this->createUser('admin', null, 'Admin');
        $firstTask = $this->createTask($admin, $department, ['status' => 'completed']);
        $secondTask = $this->createTask($admin, $department, ['status' => 'completed']);
        $this->createHistory($firstTask, $admin, 'status_changed', 'pending', 'completed', '2026-12-14 08:00:00');
        $this->createHistory($secondTask, $admin, 'status_changed', 'in_progress', 'completed', '2026-12-17 08:00:00');

        $this->getReport($admin, [
            'from' => '2026-12-14',
            'to' => '2026-12-17',
            'interval' => 'week',
        ])
            ->assertOk()
            ->assertJsonCount(1, 'data.completion_trend')
            ->assertJsonPath('data.completion_trend.0.period', '2026-W51')
            ->assertJsonPath('data.completion_trend.0.completion_count', 2);

        $this->getReport($admin, [
            'from' => '2026-12-01',
            'to' => '2026-12-31',
            'interval' => 'month',
        ])
            ->assertOk()
            ->assertJsonPath('data.completion_trend.0.period', '2026-12')
            ->assertJsonPath('data.completion_trend.0.completion_count', 2);
    }

    public function test_snapshot_date_filters_are_inclusive_and_validate_all_filters(): void
    {
        $department = $this->createDepartment('Operations');
        $admin = $this->createUser('admin', null, 'Admin');
        $before = $this->createTask($admin, $department);
        $during = $this->createTask($admin, $department);
        $after = $this->createTask($admin, $department);
        $before->forceFill(['created_at' => '2026-12-16 23:59:59'])->save();
        $during->forceFill(['created_at' => '2026-12-17 00:00:00'])->save();
        $after->forceFill(['created_at' => '2026-12-18 00:00:00'])->save();

        $this->getReport($admin, [
            'from' => '2026-12-17',
            'to' => '2026-12-17',
        ])
            ->assertOk()
            ->assertJsonPath('data.overview.total_tasks', 1);

        $invalidFilters = [
            ['from' => '17-12-2026'],
            ['from' => '2026-12-18', 'to' => '2026-12-17'],
            ['status' => 'blocked'],
            ['priority' => 'critical'],
            ['interval' => 'year'],
            ['department_id' => 999],
            ['employee_id' => 999],
            ['unknown_filter' => 'value'],
        ];

        foreach ($invalidFilters as $filters) {
            $this->getReport($admin, $filters)->assertUnprocessable();
        }
    }

    public function test_manager_and_employee_breakdowns_do_not_leak_other_users_or_departments(): void
    {
        $ownDepartment = $this->createDepartment('Operations');
        $otherDepartment = $this->createDepartment('Finance');
        $manager = $this->createUser('department_manager', $ownDepartment, 'Manager');
        $ownEmployee = $this->createUser('employee', $ownDepartment, 'Own Employee');
        $otherEmployee = $this->createUser('employee', $otherDepartment, 'Other Employee');
        $admin = $this->createUser('admin', null, 'Admin');
        $ownTask = $this->createTask($admin, $ownDepartment);
        $otherTask = $this->createTask($admin, $otherDepartment);
        $this->assign($ownTask, $ownEmployee);
        $this->assign($otherTask, $otherEmployee);

        $this->getReport($manager)
            ->assertOk()
            ->assertJsonCount(1, 'data.employee_statistics')
            ->assertJsonPath('data.employee_statistics.0.employee_id', $ownEmployee->id)
            ->assertJsonMissing(['employee_id' => $otherEmployee->id]);

        $this->getReport($manager, ['department_id' => $otherDepartment->id])
            ->assertUnprocessable();
    }

    private function getReport(User $user, array $filters = [])
    {
        Sanctum::actingAs($user->load('role'));
        $query = $filters === [] ? '' : '?'.http_build_query($filters);

        return $this->getJson('/api/reports'.$query);
    }

    private function createDepartment(string $name): Department
    {
        return Department::query()->create(['name' => $name]);
    }

    private function createUser(string $roleName, ?Department $department, string $name): User
    {
        $role = Role::query()->firstOrCreate(['name' => $roleName]);

        return User::query()->create([
            'name' => $name,
            'email' => strtolower(str_replace(' ', '.', $name)).'@example.test',
            'password' => Hash::make('fixture-password'),
            'status' => 'active',
            'role_id' => $role->id,
            'department_id' => $department?->id,
        ]);
    }

    private function createTask(User $creator, Department $department, array $overrides = []): Task
    {
        return Task::query()->create(array_merge([
            'title' => 'Report task '.uniqid(),
            'description' => 'Report test task.',
            'status' => 'pending',
            'priority' => 'medium',
            'created_by' => $creator->id,
            'department_id' => $department->id,
        ], $overrides));
    }

    private function assign(Task $task, User $employee, bool $isResponsible = false): void
    {
        DB::table('task_assignments')->insert([
            'task_id' => $task->id,
            'user_id' => $employee->id,
            'is_responsible' => $isResponsible,
            'assigned_at' => now(),
        ]);
    }

    private function createHistory(
        Task $task,
        User $actor,
        string $action,
        ?string $oldValue,
        ?string $newValue,
        string $createdAt,
    ): void {
        TaskHistory::query()->create([
            'task_id' => $task->id,
            'user_id' => $actor->id,
            'action' => $action,
            'old_value' => $oldValue,
            'new_value' => $newValue,
            'created_at' => Carbon::parse($createdAt, 'UTC'),
        ]);
    }
}
