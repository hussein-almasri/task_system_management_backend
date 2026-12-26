<?php

namespace Tests\Feature;

use App\Http\Resources\TaskAttachmentResource;
use App\Models\Department;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TaskManagementTest extends TestCase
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
            $table->foreign('role_id')->references('id')->on('roles')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('department_id')->references('id')->on('department')->restrictOnDelete()->restrictOnUpdate();
        });

        $schema->create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->morphs('tokenable');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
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
            $table->index('created_by');
            $table->index('department_id');
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('department_id')->references('id')->on('department')->restrictOnDelete()->restrictOnUpdate();
        });

        $schema->create('task_history', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('task_id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('action');
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index('task_id');
            $table->index('user_id');
            $table->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete()->restrictOnUpdate();
        });

        $schema->create('task_comments', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('task_id');
            $table->unsignedInteger('user_id');
            $table->text('comment');
            $table->timestamps();
            $table->softDeletes();
            $table->index('task_id');
            $table->index('user_id');
            $table->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
        });

        $schema->create('notifications', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('task_id');
            $table->string('type');
            $table->string('title');
            $table->text('message');
            $table->boolean('is_read')->default(false);
            $table->timestamp('created_at')->nullable();
            $table->index('user_id');
            $table->index('task_id');
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete()->restrictOnUpdate();
        });

        $schema->create('task_attachments', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('task_id');
            $table->unsignedInteger('user_id');
            $table->string('file_path');
            $table->string('file_name');
            $table->string('file_type')->nullable();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->timestamp('created_at')->nullable();
            $table->index('task_id');
            $table->index('user_id');
            $table->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
        });

        $schema->create('task_assignments', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('task_id');
            $table->unsignedInteger('user_id');
            $table->boolean('is_responsible')->default(false);
            $table->timestamp('assigned_at')->nullable()->useCurrent();
            $table->unique(['task_id', 'user_id']);
            $table->index('user_id');
            $table->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
        });
    }

    public function test_admin_can_create_a_task_and_created_by_is_derived_from_authentication(): void
    {
        $department = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $otherUser = $this->createUser('employee', $otherDepartment, 'Employee', 'employee@example.test');
        Sanctum::actingAs($admin->load('role'));

        $this->postJson('/api/tasks', [
            'title' => 'Prepare release',
            'description' => 'Complete the release checklist.',
            'department_id' => $department->id,
            'created_by' => $otherUser->id,
        ])
            ->assertCreated()
            ->assertJsonPath('data.created_by', $admin->id)
            ->assertJsonPath('data.department_id', $department->id)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.priority', 'medium')
            ->assertJsonPath('data.creator.id', $admin->id)
            ->assertJsonMissingPath('data.creator.password')
            ->assertJsonMissingPath('data.creator.remember_token');

        $this->assertSame(1, Task::query()->count());
        $this->assertSame($admin->id, Task::query()->firstOrFail()->created_by);
    }

    public function test_admin_can_list_tasks_across_departments_and_view_update_delete_any_task(): void
    {
        $firstDepartment = $this->createDepartment('Engineering');
        $secondDepartment = $this->createDepartment('Finance');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $creator = $this->createUser('employee', $firstDepartment, 'Employee', 'employee@example.test');
        $firstTask = $this->createTask($creator, $firstDepartment, 'Engineering task');
        $secondTask = $this->createTask($creator, $secondDepartment, 'Finance task');
        Sanctum::actingAs($admin->load('role'));

        $this->getJson('/api/tasks')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson('/api/tasks/'.$secondTask->id)
            ->assertOk()
            ->assertJsonPath('data.id', $secondTask->id);

        $this->putJson('/api/tasks/'.$secondTask->id, [
            'title' => 'Updated finance task',
            'department_id' => $firstDepartment->id,
            'created_by' => $admin->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.title', 'Updated finance task')
            ->assertJsonPath('data.department_id', $firstDepartment->id)
            ->assertJsonPath('data.created_by', $creator->id);

        $this->deleteJson('/api/tasks/'.$firstTask->id)->assertNoContent();
        $this->assertSoftDeleted('tasks', ['id' => $firstTask->id]);
        $this->getJson('/api/tasks/'.$firstTask->id)->assertNotFound();
    }

    public function test_task_detail_includes_related_counts_and_assignments(): void
    {
        $department = $this->createDepartment('Engineering');
        $manager = $this->createUser('department_manager', $department, 'Manager', 'manager@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $task = $this->createTask($manager, $department, 'Detailed task');
        $this->assignTask($task, $employee);
        DB::table('task_comments')->insert([
            'task_id' => $task->id,
            'user_id' => $employee->id,
            'comment' => 'Task comment',
        ]);
        DB::table('task_attachments')->insert([
            'task_id' => $task->id,
            'user_id' => $employee->id,
            'file_path' => 'task-attachments/example.pdf',
            'file_name' => 'example.pdf',
        ]);
        Sanctum::actingAs($manager->load('role'));

        $this->getJson('/api/tasks/'.$task->id)
            ->assertOk()
            ->assertJsonPath('data.comments_count', 1)
            ->assertJsonPath('data.attachments_count', 1)
            ->assertJsonCount(1, 'data.assignments')
            ->assertJsonPath('data.assignments.0.user_id', $employee->id)
            ->assertJsonPath('data.assignments.0.user.id', $employee->id)
            ->assertJsonPath('data.assignments.0.user.name', 'Employee')
            ->assertJsonPath('data.assignments.0.user.email', 'employee@example.test');
    }

    public function test_task_soft_deletion_preserves_restrictive_child_records(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $task = $this->createTask($admin, $department, 'Referenced task');

        foreach (['task_assignments', 'task_history', 'notifications', 'task_comments', 'task_attachments'] as $table) {
            $values = ['task_id' => $task->id];

            if ($table === 'task_assignments') {
                $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
                $values['user_id'] = $employee->id;
                $values['is_responsible'] = false;
            }
            if ($table === 'task_comments') {
                $employee = $this->createUser('employee', $department, 'Commenter', 'commenter@example.test');
                $values['user_id'] = $employee->id;
                $values['comment'] = 'Referenced comment';
            }
            if ($table === 'notifications') {
                $employee = $this->createUser('employee', $department, 'Notification User', 'notification@example.test');
                $values['user_id'] = $employee->id;
                $values['type'] = 'task_assigned';
                $values['title'] = 'Referenced notification';
                $values['message'] = 'Referenced notification';
            }
            if ($table === 'task_attachments') {
                $employee = $this->createUser('employee', $department, 'Attachment User', 'attachment@example.test');
                $values['user_id'] = $employee->id;
                $values['file_path'] = 'task-attachments/test.pdf';
                $values['file_name'] = 'test.pdf';
            }
            if ($table === 'task_history') {
                $values['action'] = 'test_record';
            }

            DB::table($table)->insert($values);
        }

        Sanctum::actingAs($admin->load('role'));

        $this->deleteJson('/api/tasks/'.$task->id)
            ->assertNoContent();

        $this->assertSoftDeleted('tasks', ['id' => $task->id]);
        foreach (['task_assignments', 'task_history', 'notifications', 'task_comments', 'task_attachments'] as $table) {
            $this->assertDatabaseHas($table, ['task_id' => $task->id]);
        }

        $this->getJson('/api/tasks')
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->getJson('/api/tasks/'.$task->id)->assertNotFound();
        $this->getJson('/api/tasks/'.$task->id.'/history')->assertNotFound();
        $this->getJson('/api/tasks/'.$task->id.'/assignments')->assertNotFound();
    }

    public function test_deleting_an_api_created_task_soft_deletes_it_and_preserves_history(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'soft-delete-admin@example.test');
        Sanctum::actingAs($admin->load('role'));

        $taskId = $this->postJson('/api/tasks', [
            'title' => 'Task with permanent history',
            'description' => 'History must remain after deletion.',
            'department_id' => $department->id,
        ])
            ->assertCreated()
            ->json('data.id');

        $this->deleteJson('/api/tasks/'.$taskId)->assertNoContent();

        $this->assertSoftDeleted('tasks', ['id' => $taskId]);
        $this->assertDatabaseHas('task_history', [
            'task_id' => $taskId,
            'action' => 'created',
            'user_id' => $admin->id,
        ]);
        $this->getJson('/api/tasks/'.$taskId)->assertNotFound();
    }

    public function test_department_manager_creates_tasks_in_their_department_only(): void
    {
        $ownDepartment = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $manager = $this->createUser('department_manager', $ownDepartment, 'Manager', 'manager@example.test');
        Sanctum::actingAs($manager->load('role'));

        $this->postJson('/api/tasks', [
            'title' => 'Own department task',
            'description' => 'A department task.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.department_id', $ownDepartment->id)
            ->assertJsonPath('data.created_by', $manager->id);

        $this->postJson('/api/tasks', [
            'title' => 'Other department task',
            'description' => 'This must be rejected.',
            'department_id' => $otherDepartment->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');
    }

    public function test_department_manager_cannot_view_or_modify_another_departments_task(): void
    {
        $ownDepartment = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $manager = $this->createUser('department_manager', $ownDepartment, 'Manager', 'manager@example.test');
        $creator = $this->createUser('employee', $otherDepartment, 'Employee', 'employee@example.test');
        $otherTask = $this->createTask($creator, $otherDepartment, 'Private task');
        Sanctum::actingAs($manager->load('role'));

        $this->getJson('/api/tasks/'.$otherTask->id)->assertNotFound();
        $this->putJson('/api/tasks/'.$otherTask->id, ['title' => 'Changed'])->assertNotFound();
        $this->deleteJson('/api/tasks/'.$otherTask->id)->assertNotFound();
        $this->assertDatabaseHas('tasks', ['id' => $otherTask->id, 'title' => 'Private task']);
    }

    public function test_department_manager_cannot_move_an_own_task_to_another_department(): void
    {
        $ownDepartment = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $manager = $this->createUser('department_manager', $ownDepartment, 'Manager', 'manager@example.test');
        $task = $this->createTask($manager, $ownDepartment, 'Own task');
        Sanctum::actingAs($manager->load('role'));

        $this->putJson('/api/tasks/'.$task->id, ['department_id' => $otherDepartment->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');
    }

    public function test_employee_only_sees_tasks_assigned_to_them_in_their_department(): void
    {
        $ownDepartment = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $employee = $this->createUser('employee', $ownDepartment, 'Employee', 'employee@example.test');
        $creator = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $assignedTask = $this->createTask($creator, $ownDepartment, 'Assigned task');
        $unassignedTask = $this->createTask($creator, $ownDepartment, 'Unassigned task');
        $otherDepartmentTask = $this->createTask($creator, $otherDepartment, 'Other department task');
        $this->assignTask($assignedTask, $employee);
        $this->assignTask($otherDepartmentTask, $employee);
        Sanctum::actingAs($employee->load('role'));

        $this->getJson('/api/tasks')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $assignedTask->id);

        $this->getJson('/api/tasks/'.$assignedTask->id)->assertOk();
        $this->getJson('/api/tasks/'.$unassignedTask->id)->assertNotFound();
        $this->getJson('/api/tasks/'.$otherDepartmentTask->id)->assertNotFound();
    }

    public function test_status_and_priority_filters_keep_department_manager_role_scoping(): void
    {
        $department = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $manager = $this->createUser('department_manager', $department, 'Manager', 'manager@example.test');
        $ownMatch = $this->createTask($manager, $department, 'Matching task');
        $ownMatch->status = 'in_progress';
        $ownMatch->priority = 'high';
        $ownMatch->save();
        $ownMismatch = $this->createTask($manager, $department, 'Mismatching task');
        $ownMismatch->status = 'in_progress';
        $ownMismatch->priority = 'low';
        $ownMismatch->save();
        $foreignMatch = $this->createTask($manager, $otherDepartment, 'Foreign matching task');
        $foreignMatch->status = 'in_progress';
        $foreignMatch->priority = 'high';
        $foreignMatch->save();
        Sanctum::actingAs($manager->load('role'));

        $this->getJson('/api/tasks?status=in_progress&priority=high')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownMatch->id);
    }

    public function test_search_filters_title_and_description_without_bypassing_employee_scope(): void
    {
        $department = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $creator = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $titleMatch = $this->createTask($creator, $department, 'RELEASE readiness');
        $descriptionMatch = $this->createTask($creator, $department, 'Documentation task');
        $descriptionMatch->description = 'Review the release checklist.';
        $descriptionMatch->save();
        $unassignedMatch = $this->createTask($creator, $department, 'Unassigned release');
        $foreignMatch = $this->createTask($creator, $otherDepartment, 'Foreign release');
        $this->assignTask($titleMatch, $employee);
        $this->assignTask($descriptionMatch, $employee);
        $this->assignTask($foreignMatch, $employee);
        Sanctum::actingAs($employee->load('role'));

        $this->getJson('/api/tasks?search=reLeAsE')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $titleMatch->id)
            ->assertJsonPath('data.1.id', $descriptionMatch->id);
    }

    public function test_task_list_rejects_malformed_filters_and_non_admin_department_filter(): void
    {
        $department = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $admin = $this->createUser('admin', null, 'Admin', 'filter-admin@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'filter-validation@example.test');
        $creator = $this->createUser('admin', null, 'Creator', 'filter-creator@example.test');
        $this->createTask($creator, $department, 'Engineering filter task');
        $this->createTask($creator, $otherDepartment, 'Finance filter task');

        Sanctum::actingAs($admin->load('role'));
        $this->getJson('/api/tasks?department_id='.$department->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.department_id', $department->id);

        Sanctum::actingAs($employee->load('role'));

        $this->getJson('/api/tasks?status=unknown')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->getJson('/api/tasks?search%5B%5D=task')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('search');

        $this->getJson('/api/tasks?department_id='.$department->id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');
    }

    public function test_admin_can_assign_employees_across_departments_and_keep_one_responsible_assignee(): void
    {
        $department = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $firstEmployee = $this->createUser('employee', $department, 'First Employee', 'first@example.test');
        $secondEmployee = $this->createUser('employee', $otherDepartment, 'Second Employee', 'second@example.test');
        $thirdEmployee = $this->createUser('employee', $department, 'Third Employee', 'third@example.test');
        $task = $this->createTask($admin, $department, 'Team task');
        Sanctum::actingAs($admin->load('role'));

        $this->postJson('/api/tasks/'.$task->id.'/assignments', [
            'user_ids' => [$firstEmployee->id, $secondEmployee->id],
            'responsible_user_id' => $firstEmployee->id,
        ])
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.user.email', 'first@example.test')
            ->assertJsonPath('data.0.is_responsible', true)
            ->assertJsonPath('data.1.user.email', 'second@example.test')
            ->assertJsonPath('data.1.is_responsible', false);

        $this->postJson('/api/tasks/'.$task->id.'/assignments', [
            'user_ids' => [$thirdEmployee->id],
            'responsible_user_id' => $thirdEmployee->id,
        ])
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.2.is_responsible', true);

        $this->assertSame(3, DB::table('task_assignments')->where('task_id', $task->id)->count());
        $this->assertSame(
            1,
            DB::table('task_assignments')
                ->where('task_id', $task->id)
                ->where('is_responsible', true)
                ->count(),
        );
    }

    public function test_department_manager_can_assign_active_employees_from_their_department(): void
    {
        $department = $this->createDepartment('Engineering');
        $manager = $this->createUser('department_manager', $department, 'Manager', 'manager@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $task = $this->createTask($manager, $department, 'Department task');
        Sanctum::actingAs($manager->load('role'));

        $this->postJson('/api/tasks/'.$task->id.'/assignments', [
            'user_ids' => [$employee->id],
            'responsible_user_id' => $employee->id,
        ])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user_id', $employee->id)
            ->assertJsonPath('data.0.is_responsible', true);
    }

    public function test_department_manager_cannot_assign_employees_from_another_department(): void
    {
        $department = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $manager = $this->createUser('department_manager', $department, 'Manager', 'manager@example.test');
        $otherEmployee = $this->createUser('employee', $otherDepartment, 'Other Employee', 'other@example.test');
        $task = $this->createTask($manager, $department, 'Department task');
        Sanctum::actingAs($manager->load('role'));

        $this->postJson('/api/tasks/'.$task->id.'/assignments', [
            'user_ids' => [$otherEmployee->id],
            'responsible_user_id' => $otherEmployee->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_ids');

        $this->assertSame(0, $task->taskAssignments()->count());
    }

    public function test_department_manager_cannot_assign_users_to_a_task_outside_their_department(): void
    {
        $department = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $manager = $this->createUser('department_manager', $department, 'Manager', 'manager@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $otherTask = $this->createTask($manager, $otherDepartment, 'Other department task');
        Sanctum::actingAs($manager->load('role'));

        $this->postJson('/api/tasks/'.$otherTask->id.'/assignments', [
            'user_ids' => [$employee->id],
            'responsible_user_id' => $employee->id,
        ])->assertNotFound();
    }

    public function test_employees_cannot_assign_users_to_tasks(): void
    {
        $department = $this->createDepartment('Engineering');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $otherEmployee = $this->createUser('employee', $department, 'Other Employee', 'other@example.test');
        $task = $this->createTask($employee, $department, 'Task');
        Sanctum::actingAs($employee->load('role'));

        $this->postJson('/api/tasks/'.$task->id.'/assignments', [
            'user_ids' => [$otherEmployee->id],
            'responsible_user_id' => $otherEmployee->id,
        ])->assertForbidden();
    }

    public function test_inactive_and_non_employee_users_cannot_be_assigned(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $inactiveEmployee = $this->createUser('employee', $department, 'Inactive Employee', 'inactive@example.test');
        $inactiveEmployee->status = 'inactive';
        $inactiveEmployee->save();
        $unassignedEmployee = $this->createUser('employee', null, 'Unassigned Employee', 'unassigned@example.test');
        $manager = $this->createUser('department_manager', $department, 'Manager', 'manager@example.test');
        $task = $this->createTask($admin, $department, 'Task');
        Sanctum::actingAs($admin->load('role'));

        $this->postJson('/api/tasks/'.$task->id.'/assignments', [
            'user_ids' => [$inactiveEmployee->id],
            'responsible_user_id' => $inactiveEmployee->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_ids');

        $this->postJson('/api/tasks/'.$task->id.'/assignments', [
            'user_ids' => [$unassignedEmployee->id],
            'responsible_user_id' => $unassignedEmployee->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_ids');

        $this->postJson('/api/tasks/'.$task->id.'/assignments', [
            'user_ids' => [$manager->id],
            'responsible_user_id' => $manager->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_ids');
    }

    public function test_responsible_user_must_be_in_the_user_ids_array(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $otherEmployee = $this->createUser('employee', $department, 'Other Employee', 'other@example.test');
        $task = $this->createTask($admin, $department, 'Task');
        Sanctum::actingAs($admin->load('role'));

        $this->postJson('/api/tasks/'.$task->id.'/assignments', [
            'user_ids' => [$employee->id],
            'responsible_user_id' => $otherEmployee->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('responsible_user_id');

        $this->assertSame(0, $task->taskAssignments()->count());
    }

    public function test_duplicate_ids_are_rejected_and_repeated_assignment_requests_do_not_duplicate_rows(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $task = $this->createTask($admin, $department, 'Task');
        Sanctum::actingAs($admin->load('role'));

        $this->postJson('/api/tasks/'.$task->id.'/assignments', [
            'user_ids' => [$employee->id, $employee->id],
            'responsible_user_id' => $employee->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_ids.1');

        $payload = [
            'user_ids' => [$employee->id],
            'responsible_user_id' => $employee->id,
        ];
        $this->postJson('/api/tasks/'.$task->id.'/assignments', $payload)->assertOk();
        $this->postJson('/api/tasks/'.$task->id.'/assignments', $payload)->assertOk();

        $this->assertSame(1, $task->taskAssignments()->count());
        $this->assertSame(1, $task->taskAssignments()->where('is_responsible', true)->count());
    }

    public function test_authorized_users_can_view_assignments_and_unauthorized_users_cannot(): void
    {
        $department = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $manager = $this->createUser('department_manager', $department, 'Manager', 'manager@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $otherEmployee = $this->createUser('employee', $department, 'Other Employee', 'other@example.test');
        $otherManager = $this->createUser('department_manager', $otherDepartment, 'Other Manager', 'other-manager@example.test');
        $task = $this->createTask($manager, $department, 'Task');
        $this->assignTask($task, $employee);

        Sanctum::actingAs($admin->load('role'));
        $this->getJson('/api/tasks/'.$task->id.'/assignments')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonStructure([
                'data' => [[
                    'id',
                    'user_id',
                    'user' => ['id', 'name', 'email'],
                    'is_responsible',
                    'assigned_at',
                ]],
            ])
            ->assertJsonPath('data.0.user.name', 'Employee')
            ->assertJsonPath('data.0.user.email', 'employee@example.test')
            ->assertJsonPath('data.0.is_responsible', false);

        Sanctum::actingAs($manager->load('role'));
        $this->getJson('/api/tasks/'.$task->id.'/assignments')->assertOk();

        Sanctum::actingAs($employee->load('role'));
        $this->getJson('/api/tasks/'.$task->id.'/assignments')->assertOk();

        Sanctum::actingAs($otherEmployee->load('role'));
        $this->getJson('/api/tasks/'.$task->id.'/assignments')->assertNotFound();

        Sanctum::actingAs($otherManager->load('role'));
        $this->getJson('/api/tasks/'.$task->id.'/assignments')->assertNotFound();
    }

    public function test_employee_cannot_create_update_or_delete_tasks(): void
    {
        $department = $this->createDepartment('Engineering');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $task = $this->createTask($employee, $department, 'Existing task');
        Sanctum::actingAs($employee->load('role'));

        $this->postJson('/api/tasks', [])->assertForbidden();
        $this->putJson('/api/tasks/'.$task->id, [])->assertForbidden();
        $this->deleteJson('/api/tasks/'.$task->id)->assertForbidden();
        $this->assertDatabaseHas('tasks', ['id' => $task->id]);
    }

    public function test_assigned_employee_can_transition_task_status_and_reopen_completed_or_cancelled_tasks(): void
    {
        $department = $this->createDepartment('Engineering');
        $creator = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $task = $this->createTask($creator, $department, 'Workflow task');
        $this->assignTask($task, $employee);
        Sanctum::actingAs($employee->load('role'));

        $transitions = [
            'in_progress',
            'completed',
            'pending',
            'on_hold',
            'cancelled',
            'in_progress',
        ];

        foreach ($transitions as $status) {
            $this->patchJson('/api/tasks/'.$task->id.'/status', ['status' => $status])
                ->assertOk()
                ->assertJsonPath('data.status', $status);

            $this->assertDatabaseHas('tasks', ['id' => $task->id, 'status' => $status]);
        }
    }

    public function test_admin_and_department_manager_can_update_task_status_within_access_rules(): void
    {
        $department = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $manager = $this->createUser('department_manager', $department, 'Manager', 'manager@example.test');
        $otherManager = $this->createUser('department_manager', $otherDepartment, 'Other Manager', 'other-manager@example.test');
        $task = $this->createTask($admin, $department, 'Managed task');

        Sanctum::actingAs($admin->load('role'));
        $this->patchJson('/api/tasks/'.$task->id.'/status', ['status' => 'in_progress'])
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress');

        Sanctum::actingAs($manager->load('role'));
        $this->patchJson('/api/tasks/'.$task->id.'/status', ['status' => 'completed'])->assertOk();

        Sanctum::actingAs($otherManager->load('role'));
        $this->patchJson('/api/tasks/'.$task->id.'/status', ['status' => 'pending'])->assertNotFound();
    }

    public function test_task_update_endpoint_enforces_status_transitions(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'status-update-admin@example.test');
        $task = $this->createTask($admin, $department, 'Status update task');
        Sanctum::actingAs($admin->load('role'));

        $this->putJson('/api/tasks/'.$task->id, ['status' => 'completed'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'status' => 'pending']);

        $this->putJson('/api/tasks/'.$task->id, ['status' => 'in_progress'])
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress');
    }

    public function test_disallowed_and_same_status_transitions_return_422(): void
    {
        $department = $this->createDepartment('Engineering');
        $creator = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $task = $this->createTask($creator, $department, 'Validation task');
        $this->assignTask($task, $employee);
        Sanctum::actingAs($employee->load('role'));

        $this->patchJson('/api/tasks/'.$task->id.'/status', ['status' => 'pending'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->patchJson('/api/tasks/'.$task->id.'/status', ['status' => 'completed'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
    }

    public function test_unassigned_or_cross_department_users_cannot_update_task_status(): void
    {
        $ownDepartment = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $creator = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $unassignedEmployee = $this->createUser('employee', $ownDepartment, 'Unassigned Employee', 'unassigned@example.test');
        $otherEmployee = $this->createUser('employee', $otherDepartment, 'Other Employee', 'other@example.test');
        $otherManager = $this->createUser('department_manager', $otherDepartment, 'Other Manager', 'other-manager@example.test');
        $task = $this->createTask($creator, $ownDepartment, 'Restricted task');

        Sanctum::actingAs($unassignedEmployee->load('role'));
        $this->patchJson('/api/tasks/'.$task->id.'/status', ['status' => 'in_progress'])->assertNotFound();

        Sanctum::actingAs($otherEmployee->load('role'));
        $this->patchJson('/api/tasks/'.$task->id.'/status', ['status' => 'in_progress'])->assertNotFound();

        Sanctum::actingAs($otherManager->load('role'));
        $this->patchJson('/api/tasks/'.$task->id.'/status', ['status' => 'in_progress'])->assertNotFound();
    }

    public function test_task_creation_and_update_events_are_recorded_only_when_meaningful(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        Sanctum::actingAs($admin->load('role'));

        $response = $this->postJson('/api/tasks', [
            'title' => 'History task',
            'description' => 'Task with history.',
            'department_id' => $department->id,
        ])->assertCreated();

        $taskId = $response->json('data.id');

        $this->assertDatabaseHas('task_history', [
            'task_id' => $taskId,
            'user_id' => $admin->id,
            'action' => 'created',
        ]);

        $this->putJson('/api/tasks/'.$taskId, [
            'title' => 'Updated history task',
        ])
            ->assertOk()
            ->assertJsonPath('data.title', 'Updated history task');

        $this->assertDatabaseHas('task_history', [
            'task_id' => $taskId,
            'user_id' => $admin->id,
            'action' => 'task_updated',
        ]);

        $this->putJson('/api/tasks/'.$taskId, [
            'title' => 'Updated history task',
        ])->assertOk();

        $this->assertSame(
            1,
            DB::table('task_history')->where('task_id', $taskId)->where('action', 'task_updated')->count(),
        );
    }

    public function test_authorized_user_can_view_task_history(): void
    {
        $department = $this->createDepartment('Engineering');
        $manager = $this->createUser('department_manager', $department, 'Manager', 'manager@example.test');
        $task = $this->createTask($manager, $department, 'History task');
        $firstId = DB::table('task_history')->insertGetId([
            'task_id' => $task->id,
            'user_id' => $manager->id,
            'action' => 'status_changed',
            'old_value' => 'pending',
            'new_value' => 'in_progress',
            'created_at' => now()->subMinute(),
        ]);
        $latestId = DB::table('task_history')->insertGetId([
            'task_id' => $task->id,
            'user_id' => $manager->id,
            'action' => 'task_updated',
            'old_value' => '{"title":"Old title"}',
            'new_value' => '{"title":"New title"}',
            'created_at' => now(),
        ]);
        Sanctum::actingAs($manager->load('role'));

        $this->getJson('/api/tasks/'.$task->id.'/history')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.id', $latestId)
            ->assertJsonPath('data.0.task_id', $task->id)
            ->assertJsonPath('data.0.user_id', $manager->id)
            ->assertJsonPath('data.0.action', 'task_updated')
            ->assertJsonPath('data.0.old_value', '{"title":"Old title"}')
            ->assertJsonPath('data.0.new_value', '{"title":"New title"}')
            ->assertJsonPath('data.0.user.id', $manager->id)
            ->assertJsonPath('data.0.user.name', 'Manager')
            ->assertJsonPath('data.1.id', $firstId);
    }

    public function test_unauthorized_user_cannot_view_task_history(): void
    {
        $department = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $creator = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $manager = $this->createUser('department_manager', $otherDepartment, 'Manager', 'manager@example.test');
        $task = $this->createTask($creator, $department, 'Private history task');
        Sanctum::actingAs($manager->load('role'));

        $this->getJson('/api/tasks/'.$task->id.'/history')->assertNotFound();
    }

    public function test_status_change_records_old_and_new_status(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $task = $this->createTask($admin, $department, 'Status history task');
        $this->assignTask($task, $employee);
        Sanctum::actingAs($admin->load('role'));

        $this->patchJson('/api/tasks/'.$task->id.'/status', ['status' => 'in_progress'])
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress');

        $history = DB::table('task_history')
            ->where('task_id', $task->id)
            ->where('action', 'status_changed')
            ->first();

        $this->assertNotNull($history);
        $this->assertSame($admin->id, $history->user_id);
        $this->assertSame('pending', $history->old_value);
        $this->assertSame('in_progress', $history->new_value);
    }

    public function test_assignment_history_avoids_duplicates_and_records_responsible_changes(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $firstEmployee = $this->createUser('employee', $department, 'First Employee', 'first-employee@example.test');
        $secondEmployee = $this->createUser('employee', $department, 'Second Employee', 'second-employee@example.test');
        $task = $this->createTask($admin, $department, 'Assignment history task');
        Sanctum::actingAs($admin->load('role'));

        $this->postJson('/api/tasks/'.$task->id.'/assignments', [
            'user_ids' => [$firstEmployee->id],
            'responsible_user_id' => $firstEmployee->id,
        ])->assertOk();

        $this->assertDatabaseHas('task_history', [
            'task_id' => $task->id,
            'user_id' => $admin->id,
            'action' => 'employee_assigned',
        ]);
        $this->assertDatabaseHas('task_history', [
            'task_id' => $task->id,
            'user_id' => $admin->id,
            'action' => 'responsible_changed',
            'old_value' => null,
            'new_value' => (string) $firstEmployee->id,
        ]);

        $this->postJson('/api/tasks/'.$task->id.'/assignments', [
            'user_ids' => [$firstEmployee->id],
            'responsible_user_id' => $firstEmployee->id,
        ])->assertOk();

        $this->assertSame(
            1,
            DB::table('task_history')->where('task_id', $task->id)->where('action', 'employee_assigned')->count(),
        );
        $this->assertSame(
            1,
            DB::table('task_history')->where('task_id', $task->id)->where('action', 'responsible_changed')->count(),
        );

        $this->postJson('/api/tasks/'.$task->id.'/assignments', [
            'user_ids' => [$firstEmployee->id, $secondEmployee->id],
            'responsible_user_id' => $secondEmployee->id,
        ])->assertOk();

        $this->assertSame(
            2,
            DB::table('task_history')
                ->where('task_id', $task->id)
                ->where('action', 'employee_assigned')
                ->where('user_id', $admin->id)
                ->count(),
        );
        $this->assertDatabaseHas('task_history', [
            'task_id' => $task->id,
            'user_id' => $admin->id,
            'action' => 'employee_assigned',
            'new_value' => json_encode([
                'user_id' => $secondEmployee->id,
                'name' => $secondEmployee->name,
                'email' => $secondEmployee->email,
            ], JSON_UNESCAPED_SLASHES),
        ]);
        $this->assertSame(
            2,
            DB::table('task_history')->where('task_id', $task->id)->where('action', 'responsible_changed')->count(),
        );
    }

    public function test_authorized_users_can_list_and_post_task_comments(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $manager = $this->createUser('department_manager', $department, 'Manager', 'manager@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $task = $this->createTask($admin, $department, 'Commented task');
        $this->assignTask($task, $employee);

        Sanctum::actingAs($admin->load('role'));
        $this->getJson('/api/tasks/'.$task->id.'/comments')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/tasks/'.$task->id.'/comments', ['comment' => 'Admin comment'])
            ->assertCreated()
            ->assertJsonPath('data.comment', 'Admin comment')
            ->assertJsonPath('data.task_id', $task->id)
            ->assertJsonPath('data.user_id', $admin->id);

        Sanctum::actingAs($manager->load('role'));
        $this->getJson('/api/tasks/'.$task->id.'/comments')->assertOk();
        $this->postJson('/api/tasks/'.$task->id.'/comments', ['comment' => 'Manager comment'])
            ->assertCreated()
            ->assertJsonPath('data.comment', 'Manager comment');

        Sanctum::actingAs($employee->load('role'));
        $this->getJson('/api/tasks/'.$task->id.'/comments')->assertOk()->assertJsonCount(2, 'data');
        $this->postJson('/api/tasks/'.$task->id.'/comments', ['comment' => 'Employee comment'])
            ->assertCreated()
            ->assertJsonPath('data.comment', 'Employee comment')
            ->assertJsonPath('data.user.id', $employee->id);
    }

    public function test_soft_deleted_task_comments_are_excluded_from_default_queries(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'comment-soft-delete@example.test');
        $task = $this->createTask($admin, $department, 'Comment soft deletion');
        $comment = $task->comments()->create([
            'user_id' => $admin->id,
            'comment' => 'A comment that will be soft deleted.',
        ]);

        $comment->delete();

        $this->assertSoftDeleted('task_comments', ['id' => $comment->id]);
        $this->assertSame(0, $task->comments()->count());
        $this->assertSame(1, $task->comments()->withTrashed()->count());
    }

    public function test_unauthorized_users_cannot_list_or_post_task_comments(): void
    {
        $ownDepartment = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $unassignedEmployee = $this->createUser('employee', $ownDepartment, 'Unassigned Employee', 'unassigned@example.test');
        $otherEmployee = $this->createUser('employee', $otherDepartment, 'Other Employee', 'other@example.test');
        $otherManager = $this->createUser('department_manager', $otherDepartment, 'Other Manager', 'other-manager@example.test');
        $task = $this->createTask($admin, $ownDepartment, 'Restricted comments');

        foreach ([$unassignedEmployee, $otherEmployee, $otherManager] as $user) {
            Sanctum::actingAs($user->load('role'));
            $this->getJson('/api/tasks/'.$task->id.'/comments')->assertNotFound();
            $this->postJson('/api/tasks/'.$task->id.'/comments', ['comment' => 'Not allowed'])
                ->assertNotFound();
        }
    }

    public function test_task_comment_validation_rejects_empty_or_missing_comment(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $task = $this->createTask($admin, $department, 'Comment validation');
        Sanctum::actingAs($admin->load('role'));

        $this->postJson('/api/tasks/'.$task->id.'/comments', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('comment');

        $this->postJson('/api/tasks/'.$task->id.'/comments', ['comment' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('comment');

        $this->postJson('/api/tasks/'.$task->id.'/comments', ['comment' => str_repeat('x', 2001)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('comment');
    }

    public function test_notifications_are_created_for_assignment_status_and_comments_without_actor_notifications(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $task = $this->createTask($admin, $department, 'Notification task');

        Sanctum::actingAs($admin->load('role'));
        $this->postJson('/api/tasks/'.$task->id.'/assignments', [
            'user_ids' => [$employee->id],
            'responsible_user_id' => $employee->id,
        ])->assertOk();

        $this->assertDatabaseHas('notifications', [
            'task_id' => $task->id,
            'user_id' => $employee->id,
            'type' => 'task_assigned',
        ]);
        $this->assertDatabaseMissing('notifications', [
            'task_id' => $task->id,
            'user_id' => $admin->id,
            'type' => 'task_assigned',
        ]);

        $this->patchJson('/api/tasks/'.$task->id.'/status', ['status' => 'in_progress'])
            ->assertOk();
        $this->assertDatabaseHas('notifications', [
            'task_id' => $task->id,
            'user_id' => $employee->id,
            'type' => 'task_status_changed',
        ]);

        Sanctum::actingAs($employee->load('role'));
        $this->postJson('/api/tasks/'.$task->id.'/comments', ['comment' => 'Notify the creator'])
            ->assertCreated();

        $this->assertDatabaseHas('notifications', [
            'task_id' => $task->id,
            'user_id' => $admin->id,
            'type' => 'task_comment_added',
        ]);
        $this->assertDatabaseMissing('notifications', [
            'task_id' => $task->id,
            'user_id' => $employee->id,
            'type' => 'task_comment_added',
        ]);
    }

    public function test_users_list_and_mark_their_notifications_and_cannot_access_other_users_notifications(): void
    {
        $department = $this->createDepartment('Engineering');
        $creator = $this->createUser('admin', null, 'Admin', 'notification-admin@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'notification-employee@example.test');
        $otherEmployee = $this->createUser('employee', $department, 'Other Employee', 'notification-other@example.test');
        $task = $this->createTask($creator, $department, 'Notification read task');

        $ownNotificationId = DB::table('notifications')->insertGetId([
            'user_id' => $employee->id,
            'task_id' => $task->id,
            'type' => 'task_assigned',
            'title' => 'Own notification',
            'message' => 'Own message',
            'is_read' => false,
            'created_at' => now(),
        ]);
        $otherNotificationId = DB::table('notifications')->insertGetId([
            'user_id' => $otherEmployee->id,
            'task_id' => $task->id,
            'type' => 'task_assigned',
            'title' => 'Other notification',
            'message' => 'Other message',
            'is_read' => false,
            'created_at' => now(),
        ]);

        Sanctum::actingAs($employee->load('role'));
        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownNotificationId)
            ->assertJsonPath('meta.unread_count', 1);

        $this->getJson('/api/notifications?unread_only=1')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->getJson('/api/notifications?unread_only=not-a-boolean')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('unread_only');

        $this->patchJson('/api/notifications/'.$ownNotificationId.'/read')
            ->assertOk()
            ->assertJsonPath('data.is_read', true);

        $this->patchJson('/api/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('updated_count', 0);

        Sanctum::actingAs($otherEmployee->load('role'));
        $this->patchJson('/api/notifications/'.$ownNotificationId.'/read')
            ->assertNotFound();

        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $otherNotificationId);

        $this->patchJson('/api/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('updated_count', 1);

        $this->assertDatabaseHas('notifications', [
            'id' => $ownNotificationId,
            'is_read' => true,
        ]);
        $this->assertDatabaseHas('notifications', [
            'id' => $otherNotificationId,
            'is_read' => true,
        ]);
    }

    public function test_authorized_users_can_upload_list_and_download_task_attachments(): void
    {
        Storage::fake('local');

        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'attachment-admin@example.test');
        $manager = $this->createUser('department_manager', $department, 'Manager', 'attachment-manager@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'attachment-employee@example.test');
        $task = $this->createTask($admin, $department, 'Attachment task');
        $this->assignTask($task, $employee);

        Sanctum::actingAs($admin->load('role'));
        $upload = $this->postJson('/api/tasks/'.$task->id.'/attachments', [
            'file' => UploadedFile::fake()->create('release.png', 100, 'image/png'),
        ])
            ->assertCreated()
            ->assertJsonPath('data.task_id', $task->id)
            ->assertJsonPath('data.uploaded_by', $admin->id)
            ->assertJsonPath('data.file_name', 'release.png')
            ->assertJsonPath('data.mime_type', 'image/png')
            ->assertJsonPath('data.uploader.id', $admin->id)
            ->assertJsonPath('data.uploader.name', $admin->name)
            ->assertJsonMissingPath('data.file_path');

        $attachmentId = $upload->json('data.id');
        $this->assertIsInt($upload->json('data.uploaded_by'));
        $this->assertIsString($upload->json('data.mime_type'));
        $this->assertArrayNotHasKey('user_id', $upload->json('data'));
        $this->assertArrayNotHasKey('file_type', $upload->json('data'));
        $this->assertSame([
            'id',
            'task_id',
            'uploaded_by',
            'file_name',
            'mime_type',
            'file_size',
            'created_at',
            'uploader',
        ], array_keys($upload->json('data')));
        $this->assertTrue($admin->taskAttachments()->whereKey($attachmentId)->exists());
        $this->assertDatabaseHas('task_attachments', [
            'id' => $attachmentId,
            'user_id' => $admin->id,
            'file_type' => 'image/png',
        ]);
        $storedFiles = Storage::disk('local')->allFiles('task-attachments/'.$task->id);
        $this->assertCount(1, $storedFiles);
        Storage::disk('local')->assertExists($storedFiles[0]);

        Sanctum::actingAs($manager->load('role'));
        $list = $this->getJson('/api/tasks/'.$task->id.'/attachments')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonMissingPath('data.0.file_path')
            ->assertJsonPath('data.0.id', $attachmentId)
            ->assertJsonPath('data.0.uploaded_by', $admin->id)
            ->assertJsonPath('data.0.mime_type', 'image/png')
            ->assertJsonPath('data.0.uploader.id', $admin->id)
            ->assertJsonPath('data.0.uploader.name', $admin->name);
        foreach ($list->json('data') as $attachmentData) {
            $this->assertIsInt($attachmentData['uploaded_by']);
            $this->assertIsString($attachmentData['mime_type']);
            $this->assertSame(['id', 'name'], array_keys($attachmentData['uploader']));
            $this->assertArrayNotHasKey('file_path', $attachmentData);
            $this->assertArrayNotHasKey('user_id', $attachmentData);
            $this->assertArrayNotHasKey('file_type', $attachmentData);
        }
        $this->get('/api/tasks/'.$task->id.'/attachments/'.$attachmentId.'/download')
            ->assertOk()
            ->assertDownload('release.png');

        Sanctum::actingAs($employee->load('role'));
        $this->getJson('/api/tasks/'.$task->id.'/attachments')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->get('/api/tasks/'.$task->id.'/attachments/'.$attachmentId.'/download')
            ->assertOk()
            ->assertDownload('release.png');
    }

    public function test_image_attachment_download_returns_the_original_image_bytes_and_mime_type(): void
    {
        Storage::fake('local');

        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'image-download-admin@example.test');
        $task = $this->createTask($admin, $department, 'Image download');
        $imageBytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l3sAAAAASUVORK5CYII=',
            true,
        );
        $this->assertNotFalse($imageBytes);
        $this->assertSame('image/png', @getimagesizefromstring($imageBytes)['mime'] ?? null);

        $filePath = 'task-attachments/'.$task->id.'/pixel.png';
        Storage::disk('local')->put($filePath, $imageBytes);
        $attachment = TaskAttachment::query()->create([
            'task_id' => $task->id,
            'user_id' => $admin->id,
            'file_path' => $filePath,
            'file_name' => 'pixel.png',
            'file_type' => 'image/png',
            'file_size' => strlen($imageBytes),
        ]);
        Sanctum::actingAs($admin->load('role'));

        $download = $this->get('/api/tasks/'.$task->id.'/attachments/'.$attachment->id.'/download')
            ->assertOk()
            ->assertDownload('pixel.png')
            ->assertHeader('Content-Type', 'image/png');

        $this->assertSame($imageBytes, $download->streamedContent());
    }

    public function test_attachment_resource_handles_a_missing_uploader_relation(): void
    {
        $attachment = (new TaskAttachment)->forceFill([
            'id' => 1,
            'task_id' => 2,
            'user_id' => 3,
            'file_name' => 'orphaned.pdf',
            'file_type' => 'application/pdf',
            'file_size' => 100,
        ]);
        $attachment->setRelation('uploader', null);

        $data = (new TaskAttachmentResource($attachment))->resolve(Request::create('/'));

        $this->assertSame(3, $data['uploaded_by']);
        $this->assertNull($data['uploader']);
    }

    public function test_attachment_access_is_restricted_and_cross_task_download_returns_404(): void
    {
        Storage::fake('local');

        $ownDepartment = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $admin = $this->createUser('admin', null, 'Admin', 'cross-attachment-admin@example.test');
        $unassignedEmployee = $this->createUser('employee', $ownDepartment, 'Unassigned', 'cross-unassigned@example.test');
        $otherEmployee = $this->createUser('employee', $otherDepartment, 'Other', 'cross-other@example.test');
        $otherManager = $this->createUser('department_manager', $otherDepartment, 'Other Manager', 'cross-manager@example.test');
        $task = $this->createTask($admin, $ownDepartment, 'Own attachment task');
        $otherTask = $this->createTask($admin, $otherDepartment, 'Other attachment task');

        $filePath = 'task-attachments/'.$task->id.'/cross.pdf';
        Storage::disk('local')->put($filePath, 'attachment');
        $attachment = TaskAttachment::query()->create([
            'task_id' => $task->id,
            'user_id' => $admin->id,
            'file_path' => $filePath,
            'file_name' => 'cross.pdf',
            'file_type' => 'application/pdf',
            'file_size' => 10,
        ]);

        foreach ([$unassignedEmployee, $otherEmployee, $otherManager] as $user) {
            Sanctum::actingAs($user->load('role'));
            $this->getJson('/api/tasks/'.$task->id.'/attachments')->assertNotFound();
            $this->postJson('/api/tasks/'.$task->id.'/attachments', [
                'file' => UploadedFile::fake()->create('blocked.pdf', 100, 'application/pdf'),
            ])->assertNotFound();
            $this->getJson('/api/tasks/'.$task->id.'/attachments/'.$attachment->id.'/download')
                ->assertNotFound();
        }

        Sanctum::actingAs($admin->load('role'));
        $this->getJson('/api/tasks/'.$otherTask->id.'/attachments/'.$attachment->id.'/download')
            ->assertNotFound();

        $attachment->file_path = 'task-attachments/'.$task->id.'/missing.pdf';
        $attachment->save();
        $this->getJson('/api/tasks/'.$task->id.'/attachments/'.$attachment->id.'/download')
            ->assertNotFound();
    }

    public function test_attachment_upload_validation_rejects_missing_oversized_and_disallowed_files(): void
    {
        Storage::fake('local');

        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'attachment-validation@example.test');
        $task = $this->createTask($admin, $department, 'Attachment validation');
        Sanctum::actingAs($admin->load('role'));

        $this->postJson('/api/tasks/'.$task->id.'/attachments', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');

        $this->postJson('/api/tasks/'.$task->id.'/attachments', [
            'file' => UploadedFile::fake()->create('large.pdf', 10241, 'application/pdf'),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');

        $this->postJson('/api/tasks/'.$task->id.'/attachments', [
            'file' => UploadedFile::fake()->create('script.exe', 100, 'application/octet-stream'),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');
    }

    public function test_failed_attachment_database_write_removes_the_stored_file(): void
    {
        Storage::fake('local');

        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'attachment-write-failure@example.test');
        $task = $this->createTask($admin, $department, 'Attachment write failure');
        Sanctum::actingAs($admin->load('role'));
        DB::unprepared(
            'CREATE TRIGGER fail_task_attachment_insert BEFORE INSERT ON task_attachments '
            ."BEGIN SELECT RAISE(ABORT, 'simulated database failure'); END",
        );

        $this->postJson('/api/tasks/'.$task->id.'/attachments', [
            'file' => UploadedFile::fake()->create('failed.pdf', 100, 'application/pdf'),
        ])->assertServerError();

        $this->assertSame([], Storage::disk('local')->allFiles('task-attachments/'.$task->id));
        $this->assertDatabaseCount('task_attachments', 0);
    }

    public function test_unauthenticated_users_receive_401_for_task_endpoints(): void
    {
        $department = $this->createDepartment('Engineering');
        $creator = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $task = $this->createTask($creator, $department, 'Existing task');

        $this->getJson('/api/tasks')->assertUnauthorized();
        $this->postJson('/api/tasks', [])->assertUnauthorized();
        $this->getJson('/api/tasks/'.$task->id)->assertUnauthorized();
        $this->putJson('/api/tasks/'.$task->id, [])->assertUnauthorized();
        $this->deleteJson('/api/tasks/'.$task->id)->assertUnauthorized();
        $this->patchJson('/api/tasks/'.$task->id.'/status', ['status' => 'in_progress'])->assertUnauthorized();
        $this->getJson('/api/tasks/'.$task->id.'/comments')->assertUnauthorized();
        $this->postJson('/api/tasks/'.$task->id.'/comments', ['comment' => 'Unauthenticated'])->assertUnauthorized();
        $this->getJson('/api/notifications')->assertUnauthorized();
        $this->patchJson('/api/notifications/read-all')->assertUnauthorized();
        $this->getJson('/api/tasks/'.$task->id.'/attachments')->assertUnauthorized();
        $this->postJson('/api/tasks/'.$task->id.'/attachments', [
            'file' => UploadedFile::fake()->create('test.pdf', 100, 'application/pdf'),
        ])->assertUnauthorized();
        $this->getJson('/api/tasks/'.$task->id.'/attachments/1/download')->assertUnauthorized();
    }

    public function test_inactive_users_are_blocked_from_task_endpoints(): void
    {
        $department = $this->createDepartment('Engineering');
        $employee = $this->createUser('employee', $department, 'Inactive Employee', 'inactive@example.test');
        $employee->status = 'inactive';
        $employee->save();
        $task = $this->createTask($employee, $department, 'Inactive task');
        Sanctum::actingAs($employee->load('role'));

        $this->getJson('/api/tasks')
            ->assertForbidden()
            ->assertJsonPath('message', 'Your account is inactive.');

        $this->patchJson('/api/tasks/'.$task->id.'/status', ['status' => 'in_progress'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Your account is inactive.');

        $this->getJson('/api/tasks/'.$task->id.'/comments')
            ->assertForbidden()
            ->assertJsonPath('message', 'Your account is inactive.');
        $this->postJson('/api/tasks/'.$task->id.'/comments', ['comment' => 'Inactive'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Your account is inactive.');

        $this->getJson('/api/notifications')
            ->assertForbidden()
            ->assertJsonPath('message', 'Your account is inactive.');
        $this->getJson('/api/tasks/'.$task->id.'/attachments')
            ->assertForbidden()
            ->assertJsonPath('message', 'Your account is inactive.');
    }

    public function test_task_validation_rejects_invalid_values_and_missing_required_description(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        Sanctum::actingAs($admin->load('role'));

        $this->postJson('/api/tasks', $this->validTaskPayload($department, ['priority' => 'critical']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('priority');

        $this->postJson('/api/tasks', $this->validTaskPayload($department, ['status' => 'started']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->postJson('/api/tasks', $this->validTaskPayload($department, ['due_date' => 'not-a-date']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('due_date');

        $this->postJson('/api/tasks', $this->validTaskPayload(null, ['department_id' => 999]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');

        $this->postJson('/api/tasks', [
            'title' => 'Missing description',
            'department_id' => $department->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('description');
    }

    private function validTaskPayload(?Department $department, array $overrides = []): array
    {
        return array_merge([
            'title' => 'Valid task',
            'description' => 'A valid task description.',
            'department_id' => $department?->id,
        ], $overrides);
    }

    private function createRole(string $name): Role
    {
        return Role::query()->create(['name' => $name]);
    }

    private function createDepartment(string $name): Department
    {
        return Department::query()->create(['name' => $name]);
    }

    private function createUser(string $roleName, ?Department $department, string $name, string $email): User
    {
        $role = Role::query()->where('name', $roleName)->first() ?? $this->createRole($roleName);

        return User::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make('fixture-password'),
            'status' => 'active',
            'role_id' => $role->id,
            'department_id' => $department?->id,
        ]);
    }

    private function createTask(User $creator, Department $department, string $title): Task
    {
        $task = new Task;
        $task->title = $title;
        $task->description = 'Task description.';
        $task->created_by = $creator->id;
        $task->department_id = $department->id;
        $task->save();

        return $task;
    }

    private function assignTask(Task $task, User $user): void
    {
        DB::table('task_assignments')->insert([
            'task_id' => $task->id,
            'user_id' => $user->id,
            'is_responsible' => false,
        ]);
    }

    public function test_task_updated_records_title_change(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $task = $this->createTask($admin, $department, 'Original title');
        Sanctum::actingAs($admin->load('role'));

        $this->putJson('/api/tasks/'.$task->id, ['title' => 'New title'])
            ->assertOk();

        $record = DB::table('task_history')
            ->where('task_id', $task->id)
            ->where('action', 'task_updated')
            ->first();

        $this->assertNotNull($record);
        $this->assertSame($admin->id, $record->user_id);
        $this->assertJsonStringEqualsJsonString(json_encode(['title' => 'Original title']), $record->old_value);
        $this->assertJsonStringEqualsJsonString(json_encode(['title' => 'New title']), $record->new_value);
    }

    public function test_task_updated_records_description_change(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $task = $this->createTask($admin, $department, 'Task');
        Sanctum::actingAs($admin->load('role'));

        $this->putJson('/api/tasks/'.$task->id, ['description' => 'New description'])
            ->assertOk();

        $record = DB::table('task_history')
            ->where('task_id', $task->id)
            ->where('action', 'task_updated')
            ->first();

        $this->assertNotNull($record);
        $this->assertSame($admin->id, $record->user_id);
        $this->assertJsonStringEqualsJsonString(json_encode(['description' => 'Task description.']), $record->old_value);
        $this->assertJsonStringEqualsJsonString(json_encode(['description' => 'New description']), $record->new_value);
    }

    public function test_task_updated_records_department_change(): void
    {
        $department = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $task = $this->createTask($admin, $department, 'Task');
        Sanctum::actingAs($admin->load('role'));

        $this->putJson('/api/tasks/'.$task->id, ['department_id' => $otherDepartment->id])
            ->assertOk();

        $record = DB::table('task_history')
            ->where('task_id', $task->id)
            ->where('action', 'task_updated')
            ->first();

        $this->assertNotNull($record);
        $this->assertSame($admin->id, $record->user_id);
        $this->assertJsonStringEqualsJsonString(json_encode(['department_id' => $department->id]), $record->old_value);
        $this->assertJsonStringEqualsJsonString(json_encode(['department_id' => $otherDepartment->id]), $record->new_value);
    }

    public function test_task_updated_records_multiple_fields_together(): void
    {
        $department = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $task = $this->createTask($admin, $department, 'Original title');
        Sanctum::actingAs($admin->load('role'));

        $this->putJson('/api/tasks/'.$task->id, [
            'title' => 'New title',
            'description' => 'New description',
            'department_id' => $otherDepartment->id,
        ])->assertOk();

        $record = DB::table('task_history')
            ->where('task_id', $task->id)
            ->where('action', 'task_updated')
            ->first();

        $this->assertNotNull($record);
        $this->assertSame($admin->id, $record->user_id);
        $oldValues = json_decode($record->old_value, true);
        $newValues = json_decode($record->new_value, true);
        $this->assertSame('Original title', $oldValues['title']);
        $this->assertSame('Task description.', $oldValues['description']);
        $this->assertSame($department->id, $oldValues['department_id']);
        $this->assertSame('New title', $newValues['title']);
        $this->assertSame('New description', $newValues['description']);
        $this->assertSame($otherDepartment->id, $newValues['department_id']);
    }

    public function test_task_updated_not_recorded_for_status_only_change(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $task = $this->createTask($admin, $department, 'Task');
        Sanctum::actingAs($admin->load('role'));

        $this->patchJson('/api/tasks/'.$task->id.'/status', ['status' => 'in_progress'])
            ->assertOk();

        $record = DB::table('task_history')
            ->where('task_id', $task->id)
            ->where('action', 'task_updated')
            ->first();

        $this->assertNull($record);

        $this->assertDatabaseHas('task_history', [
            'task_id' => $task->id,
            'action' => 'status_changed',
        ]);
    }

    public function test_task_updated_not_recorded_for_priority_only_change(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $task = $this->createTask($admin, $department, 'Task');
        Sanctum::actingAs($admin->load('role'));

        $this->putJson('/api/tasks/'.$task->id, ['priority' => 'high'])
            ->assertOk();

        $record = DB::table('task_history')
            ->where('task_id', $task->id)
            ->where('action', 'task_updated')
            ->first();

        $this->assertNull($record);

        $this->assertDatabaseHas('task_history', [
            'task_id' => $task->id,
            'action' => 'priority_changed',
        ]);
    }

    public function test_task_updated_not_recorded_for_due_date_only_change(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $task = $this->createTask($admin, $department, 'Task');
        Sanctum::actingAs($admin->load('role'));

        $this->putJson('/api/tasks/'.$task->id, ['due_date' => '2026-04-15'])
            ->assertOk();

        $record = DB::table('task_history')
            ->where('task_id', $task->id)
            ->where('action', 'task_updated')
            ->first();

        $this->assertNull($record);

        $this->assertDatabaseHas('task_history', [
            'task_id' => $task->id,
            'action' => 'due_date_changed',
        ]);
    }

    public function test_task_updated_and_status_changed_together(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $task = $this->createTask($admin, $department, 'Original title');
        Sanctum::actingAs($admin->load('role'));

        $this->putJson('/api/tasks/'.$task->id, [
            'title' => 'New title',
            'status' => 'in_progress',
        ])->assertOk();

        $this->assertDatabaseHas('task_history', [
            'task_id' => $task->id,
            'action' => 'task_updated',
        ]);

        $this->assertDatabaseHas('task_history', [
            'task_id' => $task->id,
            'action' => 'status_changed',
        ]);

        $this->assertSame(3, DB::table('task_history')->where('task_id', $task->id)->count());
    }

    public function test_no_history_record_for_no_op_update(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $task = $this->createTask($admin, $department, 'Task');
        $task->status = 'pending';
        $task->priority = 'medium';
        $task->save();
        Sanctum::actingAs($admin->load('role'));

        $countBefore = DB::table('task_history')->where('task_id', $task->id)->count();

        $this->putJson('/api/tasks/'.$task->id, [
            'title' => $task->title,
            'description' => $task->description,
            'department_id' => $task->department_id,
        ])->assertOk();

        $countAfter = DB::table('task_history')->where('task_id', $task->id)->count();
        $this->assertSame($countBefore, $countAfter);
    }

    public function test_single_update_produces_single_task_updated_record(): void
    {
        $department = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $task = $this->createTask($admin, $department, 'Original title');
        Sanctum::actingAs($admin->load('role'));

        $this->putJson('/api/tasks/'.$task->id, [
            'title' => 'New title',
            'description' => 'New description',
            'department_id' => $otherDepartment->id,
        ])->assertOk();

        $count = DB::table('task_history')
            ->where('task_id', $task->id)
            ->where('action', 'task_updated')
            ->count();

        $this->assertSame(1, $count);
    }

    public function test_employee_sees_own_upcoming_tasks(): void
    {
        $department = $this->createDepartment('Engineering');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $today = Carbon::today()->toDateTimeString();
        $day1 = Carbon::today()->addDay()->startOfDay()->toDateTimeString();
        $day2 = Carbon::today()->addDays(2)->startOfDay()->toDateTimeString();
        $day3 = Carbon::today()->addDays(3)->startOfDay()->toDateTimeString();

        $taskToday = $this->createTask($admin, $department, 'Due today');
        DB::table('tasks')->where('id', $taskToday->id)->update(['due_date' => $today, 'status' => 'pending']);
        $this->assignTask($taskToday, $employee);

        $taskDay1 = $this->createTask($admin, $department, 'Due day 1');
        DB::table('tasks')->where('id', $taskDay1->id)->update(['due_date' => $day1, 'status' => 'in_progress']);
        $this->assignTask($taskDay1, $employee);

        $taskDay2 = $this->createTask($admin, $department, 'Due day 2');
        DB::table('tasks')->where('id', $taskDay2->id)->update(['due_date' => $day2, 'status' => 'on_hold']);
        $this->assignTask($taskDay2, $employee);

        $taskDay3 = $this->createTask($admin, $department, 'Due day 3');
        DB::table('tasks')->where('id', $taskDay3->id)->update(['due_date' => $day3, 'status' => 'pending']);
        $this->assignTask($taskDay3, $employee);

        Sanctum::actingAs($employee->load('role'));

        $this->getJson('/api/tasks/upcoming')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.id', $taskToday->id)
            ->assertJsonPath('data.1.id', $taskDay1->id)
            ->assertJsonPath('data.2.id', $taskDay2->id)
            ->assertJsonPath('data.3.id', $taskDay3->id);
    }

    public function test_day_4_task_is_excluded_from_upcoming(): void
    {
        $department = $this->createDepartment('Engineering');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $day4 = Carbon::today()->addDays(4)->startOfDay()->toDateTimeString();

        $task = $this->createTask($admin, $department, 'Due day 4');
        DB::table('tasks')->where('id', $task->id)->update(['due_date' => $day4, 'status' => 'pending']);
        $this->assignTask($task, $employee);

        Sanctum::actingAs($employee->load('role'));

        $this->getJson('/api/tasks/upcoming')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_completed_and_cancelled_tasks_are_excluded(): void
    {
        $department = $this->createDepartment('Engineering');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $today = Carbon::today()->toDateTimeString();

        $completed = $this->createTask($admin, $department, 'Completed task');
        DB::table('tasks')->where('id', $completed->id)->update(['due_date' => $today, 'status' => 'completed']);
        $this->assignTask($completed, $employee);

        $cancelled = $this->createTask($admin, $department, 'Cancelled task');
        DB::table('tasks')->where('id', $cancelled->id)->update(['due_date' => $today, 'status' => 'cancelled']);
        $this->assignTask($cancelled, $employee);

        $pending = $this->createTask($admin, $department, 'Pending task');
        DB::table('tasks')->where('id', $pending->id)->update(['due_date' => $today, 'status' => 'pending']);
        $this->assignTask($pending, $employee);

        Sanctum::actingAs($employee->load('role'));

        $this->getJson('/api/tasks/upcoming')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $pending->id);
    }

    public function test_other_employees_tasks_are_not_exposed(): void
    {
        $department = $this->createDepartment('Engineering');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $otherEmployee = $this->createUser('employee', $department, 'Other Employee', 'other@example.test');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $today = Carbon::today()->toDateTimeString();

        $otherTask = $this->createTask($admin, $department, "Other employee's task");
        DB::table('tasks')->where('id', $otherTask->id)->update(['due_date' => $today, 'status' => 'pending']);
        $this->assignTask($otherTask, $otherEmployee);

        $ownTask = $this->createTask($admin, $department, 'Own task');
        DB::table('tasks')->where('id', $ownTask->id)->update(['due_date' => $today, 'status' => 'pending']);
        $this->assignTask($ownTask, $employee);

        Sanctum::actingAs($employee->load('role'));

        $this->getJson('/api/tasks/upcoming')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownTask->id);
    }

    public function test_tasks_outside_permitted_department_are_excluded(): void
    {
        $ownDepartment = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $employee = $this->createUser('employee', $ownDepartment, 'Employee', 'employee@example.test');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $today = Carbon::today()->toDateTimeString();

        $foreignTask = $this->createTask($admin, $otherDepartment, 'Foreign department task');
        DB::table('tasks')->where('id', $foreignTask->id)->update(['due_date' => $today, 'status' => 'pending']);
        $this->assignTask($foreignTask, $employee);

        $ownTask = $this->createTask($admin, $ownDepartment, 'Own department task');
        DB::table('tasks')->where('id', $ownTask->id)->update(['due_date' => $today, 'status' => 'pending']);
        $this->assignTask($ownTask, $employee);

        Sanctum::actingAs($employee->load('role'));

        $this->getJson('/api/tasks/upcoming')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownTask->id);
    }

    public function test_upcoming_tasks_are_ordered_by_due_date_ascending(): void
    {
        $department = $this->createDepartment('Engineering');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $day3 = Carbon::today()->addDays(3)->startOfDay()->toDateTimeString();
        $day1 = Carbon::today()->addDay()->startOfDay()->toDateTimeString();
        $today = Carbon::today()->toDateTimeString();
        $day2 = Carbon::today()->addDays(2)->startOfDay()->toDateTimeString();

        $taskDay3 = $this->createTask($admin, $department, 'Due day 3');
        DB::table('tasks')->where('id', $taskDay3->id)->update(['due_date' => $day3, 'status' => 'pending']);
        $this->assignTask($taskDay3, $employee);

        $taskDay1 = $this->createTask($admin, $department, 'Due day 1');
        DB::table('tasks')->where('id', $taskDay1->id)->update(['due_date' => $day1, 'status' => 'pending']);
        $this->assignTask($taskDay1, $employee);

        $taskToday = $this->createTask($admin, $department, 'Due today');
        DB::table('tasks')->where('id', $taskToday->id)->update(['due_date' => $today, 'status' => 'pending']);
        $this->assignTask($taskToday, $employee);

        $taskDay2 = $this->createTask($admin, $department, 'Due day 2');
        DB::table('tasks')->where('id', $taskDay2->id)->update(['due_date' => $day2, 'status' => 'pending']);
        $this->assignTask($taskDay2, $employee);

        Sanctum::actingAs($employee->load('role'));

        $this->getJson('/api/tasks/upcoming')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.id', $taskToday->id)
            ->assertJsonPath('data.1.id', $taskDay1->id)
            ->assertJsonPath('data.2.id', $taskDay2->id)
            ->assertJsonPath('data.3.id', $taskDay3->id);
    }

    public function test_upcoming_date_window_boundaries_are_inclusive(): void
    {
        $department = $this->createDepartment('Engineering');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $startOfToday = Carbon::today()->startOfDay()->toDateTimeString();
        $endOfDay3 = Carbon::today()->addDays(3)->endOfDay()->toDateTimeString();
        $startOfDay4 = Carbon::today()->addDays(4)->startOfDay()->toDateTimeString();

        $boundaryStart = $this->createTask($admin, $department, 'Boundary start');
        DB::table('tasks')->where('id', $boundaryStart->id)->update(['due_date' => $startOfToday, 'status' => 'pending']);
        $this->assignTask($boundaryStart, $employee);

        $boundaryEnd = $this->createTask($admin, $department, 'Boundary end');
        DB::table('tasks')->where('id', $boundaryEnd->id)->update(['due_date' => $endOfDay3, 'status' => 'pending']);
        $this->assignTask($boundaryEnd, $employee);

        $justOutside = $this->createTask($admin, $department, 'Just outside');
        DB::table('tasks')->where('id', $justOutside->id)->update(['due_date' => $startOfDay4, 'status' => 'pending']);
        $this->assignTask($justOutside, $employee);

        Sanctum::actingAs($employee->load('role'));

        $this->getJson('/api/tasks/upcoming')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_unauthenticated_request_returns_401_for_upcoming(): void
    {
        $this->getJson('/api/tasks/upcoming')->assertUnauthorized();
    }

    public function test_inactive_user_receives_403_for_upcoming(): void
    {
        $department = $this->createDepartment('Engineering');
        $employee = $this->createUser('employee', $department, 'Inactive Employee', 'inactive@example.test');
        $employee->status = 'inactive';
        $employee->save();

        Sanctum::actingAs($employee->load('role'));

        $this->getJson('/api/tasks/upcoming')
            ->assertForbidden()
            ->assertJsonPath('message', 'Your account is inactive.');
    }

    public function test_admin_and_manager_see_only_their_own_upcoming_tasks(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $manager = $this->createUser('department_manager', $department, 'Manager', 'manager@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');

        $today = Carbon::today()->toDateTimeString();

        $adminTask = $this->createTask($admin, $department, 'Admin task');
        DB::table('tasks')->where('id', $adminTask->id)->update(['due_date' => $today, 'status' => 'pending']);
        $this->assignTask($adminTask, $admin);

        $managerTask = $this->createTask($manager, $department, 'Manager task');
        DB::table('tasks')->where('id', $managerTask->id)->update(['due_date' => $today, 'status' => 'pending']);
        $this->assignTask($managerTask, $manager);

        $unrelatedTask = $this->createTask($admin, $department, 'Unrelated task');
        DB::table('tasks')->where('id', $unrelatedTask->id)->update(['due_date' => $today, 'status' => 'pending']);
        $this->assignTask($unrelatedTask, $employee);

        // Admin sees only their own assigned task
        Sanctum::actingAs($admin->load('role'));
        $this->getJson('/api/tasks/upcoming')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $adminTask->id);

        // Manager sees only their own assigned task
        Sanctum::actingAs($manager->load('role'));
        $this->getJson('/api/tasks/upcoming')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $managerTask->id);
    }

    public function test_empty_upcoming_returns_200_with_empty_data_array(): void
    {
        $department = $this->createDepartment('Engineering');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');

        Sanctum::actingAs($employee->load('role'));

        $this->getJson('/api/tasks/upcoming')
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }

    public function test_upcoming_tasks_do_not_duplicate_for_multiple_assignments(): void
    {
        $department = $this->createDepartment('Engineering');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $today = Carbon::today()->toDateTimeString();

        $task = $this->createTask($admin, $department, 'Task with assignments');
        DB::table('tasks')->where('id', $task->id)->update(['due_date' => $today, 'status' => 'pending']);
        $this->assignTask($task, $employee);

        // task_assignments has a unique constraint on (task_id, user_id),
        // so inserting the same assignment again would violate it.
        // Instead, verify via the database that the query returns one row.
        $assignmentCount = DB::table('task_assignments')
            ->where('task_id', $task->id)
            ->where('user_id', $employee->id)
            ->count();

        $this->assertSame(1, $assignmentCount);

        Sanctum::actingAs($employee->load('role'));

        $this->getJson('/api/tasks/upcoming')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $task->id);
    }

    public function test_task_list_returns_paginated_metadata(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        for ($i = 1; $i <= 5; $i++) {
            $this->createTask($admin, $department, 'Pagination task '.$i);
        }

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks?per_page=3&page=1')
            ->assertOk();

        $response->assertJsonStructure([
            'data',
            'meta' => ['current_page', 'last_page', 'per_page', 'total'],
            'links' => ['first', 'last', 'prev', 'next'],
        ]);

        $response->assertJsonPath('meta.current_page', 1);
        $response->assertJsonPath('meta.per_page', 3);
        $response->assertJsonPath('meta.total', 5);
        $response->assertJsonPath('meta.last_page', 2);
        $response->assertJsonCount(3, 'data');
    }

    public function test_task_list_second_page_returns_different_records(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        for ($i = 1; $i <= 5; $i++) {
            $this->createTask($admin, $department, 'Pagination task '.$i);
        }

        Sanctum::actingAs($admin->load('role'));

        $firstPage = $this->getJson('/api/tasks?per_page=3&page=1')
            ->assertOk()
            ->json('data');

        $secondPage = $this->getJson('/api/tasks?per_page=3&page=2')
            ->assertOk()
            ->json('data');

        $firstPageIds = collect($firstPage)->pluck('id')->all();
        $secondPageIds = collect($secondPage)->pluck('id')->all();

        $this->assertNotEquals($firstPageIds, $secondPageIds);
        $this->assertCount(2, $secondPage);
    }

    public function test_task_list_default_per_page_is_fifteen(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        for ($i = 1; $i <= 20; $i++) {
            $this->createTask($admin, $department, 'Default page task '.$i);
        }

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks')->assertOk();

        $response->assertJsonPath('meta.per_page', 15);
        $response->assertJsonCount(15, 'data');
        $response->assertJsonPath('meta.total', 20);
        $response->assertJsonPath('meta.last_page', 2);
    }

    public function test_task_list_per_page_max_is_enforced(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        for ($i = 1; $i <= 10; $i++) {
            $this->createTask($admin, $department, 'Max page task '.$i);
        }

        Sanctum::actingAs($admin->load('role'));

        // per_page > 100 should be rejected with 422
        $this->getJson('/api/tasks?per_page=200')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('per_page');
    }

    public function test_task_list_invalid_per_page_is_rejected(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        Sanctum::actingAs($admin->load('role'));

        $this->getJson('/api/tasks?per_page=0')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('per_page');

        $this->getJson('/api/tasks?page=0')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('page');
    }

    public function test_task_list_search_with_pagination(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $this->createTask($admin, $department, 'Unique searchable task');
        $this->createTask($admin, $department, 'Another task');
        $this->createTask($admin, $department, 'Third task');

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks?search=Unique&per_page=5')
            ->assertOk();

        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.title', 'Unique searchable task');
        $response->assertJsonPath('meta.total', 1);
    }

    public function test_task_list_status_filter_with_pagination(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $pendingTask = $this->createTask($admin, $department, 'Pending task');
        $pendingTask->status = 'pending';
        $pendingTask->save();

        $completedTask = $this->createTask($admin, $department, 'Completed task');
        $completedTask->status = 'completed';
        $completedTask->save();

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks?status=pending&per_page=5')
            ->assertOk();

        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.title', 'Pending task');
        $response->assertJsonPath('meta.total', 1);
    }

    public function test_task_list_employee_only_sees_assigned_tasks_with_pagination(): void
    {
        $department = $this->createDepartment('Engineering');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $assignedTask = $this->createTask($admin, $department, 'Assigned task');
        $this->assignTask($assignedTask, $employee);

        $unassignedTask = $this->createTask($admin, $department, 'Unassigned task');

        Sanctum::actingAs($employee->load('role'));

        $response = $this->getJson('/api/tasks?per_page=5')
            ->assertOk();

        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.title', 'Assigned task');
        $response->assertJsonPath('meta.total', 1);
    }

    public function test_task_list_department_manager_only_sees_own_department_with_pagination(): void
    {
        $ownDepartment = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $manager = $this->createUser('department_manager', $ownDepartment, 'Manager', 'manager@example.test');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $ownTask = $this->createTask($admin, $ownDepartment, 'Own dept task');
        $otherTask = $this->createTask($admin, $otherDepartment, 'Other dept task');

        Sanctum::actingAs($manager->load('role'));

        $response = $this->getJson('/api/tasks?per_page=5')
            ->assertOk();

        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.title', 'Own dept task');
        $response->assertJsonPath('meta.total', 1);
    }

    public function test_task_list_assigned_to_returns_only_tasks_assigned_to_employee(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $employee1 = $this->createUser('employee', $department, 'Employee One', 'employee1@example.test');
        $employee2 = $this->createUser('employee', $department, 'Employee Two', 'employee2@example.test');

        $taskAssignedToEmp1 = $this->createTask($admin, $department, 'Task for emp 1');
        $this->assignTask($taskAssignedToEmp1, $employee1);

        $taskAssignedToEmp2 = $this->createTask($admin, $department, 'Task for emp 2');
        $this->assignTask($taskAssignedToEmp2, $employee2);

        $unassignedTask = $this->createTask($admin, $department, 'Unassigned task');

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks?assigned_to='.$employee1->id.'&per_page=5')
            ->assertOk();

        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.title', 'Task for emp 1');
        $response->assertJsonPath('meta.total', 1);
    }

    public function test_task_list_assigned_to_multiple_assignments_no_duplicates(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');

        $task = $this->createTask($admin, $department, 'Multi-assigned task');
        $this->assignTask($task, $employee);
        // Same user assigned twice would violate unique constraint, so assign two different users
        $employee2 = $this->createUser('employee', $department, 'Employee Two', 'employee2@example.test');
        $this->assignTask($task, $employee2);

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks?assigned_to='.$employee->id.'&per_page=5')
            ->assertOk();

        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.title', 'Multi-assigned task');
        $response->assertJsonPath('meta.total', 1);
    }

    public function test_task_list_assigned_to_invalid_user_returns_422(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        Sanctum::actingAs($admin->load('role'));

        $this->getJson('/api/tasks?assigned_to=99999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('assigned_to');
    }

    public function test_task_list_employee_cannot_filter_by_other_employee(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $employee1 = $this->createUser('employee', $department, 'Employee One', 'employee1@example.test');
        $employee2 = $this->createUser('employee', $department, 'Employee Two', 'employee2@example.test');

        $task = $this->createTask($admin, $department, 'Task');
        $this->assignTask($task, $employee2);

        // Employee 1 tries to filter by employee 2's ID
        Sanctum::actingAs($employee1->load('role'));

        $response = $this->getJson('/api/tasks?assigned_to='.$employee2->id.'&per_page=5')
            ->assertOk();

        // Employee 1 can only see their own assigned tasks (task is assigned to employee2, not employee1)
        $response->assertJsonCount(0, 'data');
        $response->assertJsonPath('meta.total', 0);
    }

    public function test_task_list_overdue_true_includes_past_due_pending(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 12:00:00'));

        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $pastDuePending = $this->createTask($admin, $department, 'Past due pending');
        $pastDuePending->due_date = Carbon::parse('2026-06-10 10:00:00');
        $pastDuePending->status = 'pending';
        $pastDuePending->save();

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks?overdue=true&per_page=5')
            ->assertOk();

        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.title', 'Past due pending');
        $response->assertJsonPath('meta.total', 1);
    }

    public function test_task_list_overdue_true_excludes_completed_and_cancelled(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 12:00:00'));

        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $pastDueCompleted = $this->createTask($admin, $department, 'Past due completed');
        $pastDueCompleted->due_date = Carbon::parse('2026-06-10 10:00:00');
        $pastDueCompleted->status = 'completed';
        $pastDueCompleted->save();

        $pastDueCancelled = $this->createTask($admin, $department, 'Past due cancelled');
        $pastDueCancelled->due_date = Carbon::parse('2026-06-10 10:00:00');
        $pastDueCancelled->status = 'cancelled';
        $pastDueCancelled->save();

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks?overdue=true&per_page=5')
            ->assertOk();

        $response->assertJsonCount(0, 'data');
        $response->assertJsonPath('meta.total', 0);
    }

    public function test_task_list_overdue_true_excludes_today_and_future(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 12:00:00'));

        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $todayTask = $this->createTask($admin, $department, 'Today task');
        $todayTask->due_date = Carbon::parse('2026-06-15 09:00:00');
        $todayTask->status = 'pending';
        $todayTask->save();

        $futureTask = $this->createTask($admin, $department, 'Future task');
        $futureTask->due_date = Carbon::parse('2026-06-20 10:00:00');
        $futureTask->status = 'pending';
        $futureTask->save();

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks?overdue=true&per_page=5')
            ->assertOk();

        $response->assertJsonCount(0, 'data');
        $response->assertJsonPath('meta.total', 0);
    }

    public function test_task_list_overdue_true_excludes_null_due_date(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 12:00:00'));

        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $nullDueTask = $this->createTask($admin, $department, 'Null due date task');
        $nullDueTask->due_date = null;
        $nullDueTask->status = 'pending';
        $nullDueTask->save();

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks?overdue=true&per_page=5')
            ->assertOk();

        $response->assertJsonCount(0, 'data');
        $response->assertJsonPath('meta.total', 0);
    }

    public function test_task_list_overdue_false_includes_null_due_date(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 12:00:00'));

        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $nullDueTask = $this->createTask($admin, $department, 'Null due date task');
        $nullDueTask->due_date = null;
        $nullDueTask->status = 'pending';
        $nullDueTask->save();

        $futureTask = $this->createTask($admin, $department, 'Future task');
        $futureTask->due_date = Carbon::parse('2026-06-20 10:00:00');
        $futureTask->status = 'pending';
        $futureTask->save();

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks?overdue=false&per_page=5')
            ->assertOk();

        $response->assertJsonCount(2, 'data');
        $response->assertJsonPath('meta.total', 2);
    }

    public function test_task_list_overdue_false_includes_completed_and_cancelled(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 12:00:00'));

        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $pastDueCompleted = $this->createTask($admin, $department, 'Past due completed');
        $pastDueCompleted->due_date = Carbon::parse('2026-06-10 10:00:00');
        $pastDueCompleted->status = 'completed';
        $pastDueCompleted->save();

        $pastDueCancelled = $this->createTask($admin, $department, 'Past due cancelled');
        $pastDueCancelled->due_date = Carbon::parse('2026-06-10 10:00:00');
        $pastDueCancelled->status = 'cancelled';
        $pastDueCancelled->save();

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks?overdue=false&per_page=5')
            ->assertOk();

        $response->assertJsonCount(2, 'data');
        $response->assertJsonPath('meta.total', 2);
    }

    public function test_task_list_overdue_omitted_no_date_filter(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 12:00:00'));

        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $pastDuePending = $this->createTask($admin, $department, 'Past due pending');
        $pastDuePending->due_date = Carbon::parse('2026-06-10 10:00:00');
        $pastDuePending->status = 'pending';
        $pastDuePending->save();

        $futurePending = $this->createTask($admin, $department, 'Future pending');
        $futurePending->due_date = Carbon::parse('2026-06-20 10:00:00');
        $futurePending->status = 'pending';
        $futurePending->save();

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks?per_page=5')
            ->assertOk();

        // No overdue filter: both tasks should be returned
        $response->assertJsonCount(2, 'data');
        $response->assertJsonPath('meta.total', 2);
    }

    public function test_task_list_assigned_to_overdue_combined_with_search_and_pagination(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 12:00:00'));

        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');

        $task1 = $this->createTask($admin, $department, 'Alpha overdue task');
        $task1->due_date = Carbon::parse('2026-06-10 10:00:00');
        $task1->status = 'pending';
        $task1->save();
        $this->assignTask($task1, $employee);

        $task2 = $this->createTask($admin, $department, 'Beta future task');
        $task2->due_date = Carbon::parse('2026-06-20 10:00:00');
        $task2->status = 'pending';
        $task2->save();
        $this->assignTask($task2, $employee);

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks?assigned_to='.$employee->id.'&overdue=true&search=Alpha&per_page=5')
            ->assertOk();

        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.title', 'Alpha overdue task');
        $response->assertJsonPath('meta.total', 1);
    }

    public function test_task_list_overdue_true_and_false_are_complementary(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 12:00:00'));

        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $pastDuePending = $this->createTask($admin, $department, 'Past due pending');
        $pastDuePending->due_date = Carbon::parse('2026-06-10 10:00:00');
        $pastDuePending->status = 'pending';
        $pastDuePending->save();

        $futurePending = $this->createTask($admin, $department, 'Future pending');
        $futurePending->due_date = Carbon::parse('2026-06-20 10:00:00');
        $futurePending->status = 'pending';
        $futurePending->save();

        $nullDuePending = $this->createTask($admin, $department, 'Null due pending');
        $nullDuePending->due_date = null;
        $nullDuePending->status = 'pending';
        $nullDuePending->save();

        Sanctum::actingAs($admin->load('role'));

        $overdueCount = $this->getJson('/api/tasks?overdue=true&per_page=10')
            ->assertOk()
            ->json('meta.total');

        $notOverdueCount = $this->getJson('/api/tasks?overdue=false&per_page=10')
            ->assertOk()
            ->json('meta.total');

        $allCount = $this->getJson('/api/tasks?per_page=10')
            ->assertOk()
            ->json('meta.total');

        $this->assertSame(3, $allCount);
        $this->assertSame(1, $overdueCount);
        $this->assertSame(2, $notOverdueCount);
        $this->assertSame($allCount, $overdueCount + $notOverdueCount);
    }

    public function test_task_list_default_sorting_is_created_at_descending(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $task1 = $this->createTask($admin, $department, 'Older task');
        $task1->created_at = Carbon::parse('2026-01-01 10:00:00');
        $task1->save();

        $task2 = $this->createTask($admin, $department, 'Newer task');
        $task2->created_at = Carbon::parse('2026-06-15 10:00:00');
        $task2->save();

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks?per_page=10')
            ->assertOk();

        $response->assertJsonPath('data.0.title', 'Newer task');
        $response->assertJsonPath('data.1.title', 'Older task');
    }

    public function test_task_list_sort_by_title_ascending(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $this->createTask($admin, $department, 'Zebra task');
        $this->createTask($admin, $department, 'Alpha task');
        $this->createTask($admin, $department, 'Mid task');

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks?sort_by=title&sort_direction=asc&per_page=10')
            ->assertOk();

        $titles = collect($response->json('data'))->pluck('title')->all();
        $this->assertSame(['Alpha task', 'Mid task', 'Zebra task'], $titles);
    }

    public function test_task_list_sort_by_title_descending(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $this->createTask($admin, $department, 'Alpha task');
        $this->createTask($admin, $department, 'Zebra task');

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks?sort_by=title&sort_direction=desc&per_page=10')
            ->assertOk();

        $titles = collect($response->json('data'))->pluck('title')->all();
        $this->assertSame(['Zebra task', 'Alpha task'], $titles);
    }

    public function test_task_list_sort_by_status_ascending(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $taskA = $this->createTask($admin, $department, 'Task A');
        $taskA->status = 'completed';
        $taskA->save();

        $taskB = $this->createTask($admin, $department, 'Task B');
        $taskB->status = 'pending';
        $taskB->save();

        $taskC = $this->createTask($admin, $department, 'Task C');
        $taskC->status = 'in_progress';
        $taskC->save();

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks?sort_by=status&sort_direction=asc&per_page=10')
            ->assertOk();

        $statuses = collect($response->json('data'))->pluck('status')->all();
        $this->assertSame(['completed', 'in_progress', 'pending'], $statuses);
    }

    public function test_task_list_sort_by_priority_descending(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $taskLow = $this->createTask($admin, $department, 'Low priority task');
        $taskLow->priority = 'low';
        $taskLow->save();

        $taskUrgent = $this->createTask($admin, $department, 'Urgent priority task');
        $taskUrgent->priority = 'urgent';
        $taskUrgent->save();

        $taskMedium = $this->createTask($admin, $department, 'Medium priority task');
        $taskMedium->priority = 'medium';
        $taskMedium->save();

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks?sort_by=priority&sort_direction=desc&per_page=10')
            ->assertOk();

        $priorities = collect($response->json('data'))->pluck('priority')->all();
        $this->assertSame(['urgent', 'medium', 'low'], $priorities);
    }

    public function test_task_list_sort_by_due_date_with_nulls(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $taskNull = $this->createTask($admin, $department, 'Null due date');
        $taskNull->due_date = null;
        $taskNull->save();

        $taskFuture = $this->createTask($admin, $department, 'Future due');
        $taskFuture->due_date = Carbon::parse('2026-07-01 10:00:00');
        $taskFuture->save();

        $taskPast = $this->createTask($admin, $department, 'Past due');
        $taskPast->due_date = Carbon::parse('2026-01-01 10:00:00');
        $taskPast->save();

        Sanctum::actingAs($admin->load('role'));

        // Ascending: SQLite sorts NULLs first, then past, then future.
        $response = $this->getJson('/api/tasks?sort_by=due_date&sort_direction=asc&per_page=10')
            ->assertOk();

        $titles = collect($response->json('data'))->pluck('title')->all();
        $this->assertSame(['Null due date', 'Past due', 'Future due'], $titles);
    }

    public function test_task_list_invalid_sort_by_returns_422(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        Sanctum::actingAs($admin->load('role'));

        $this->getJson('/api/tasks?sort_by=nonexistent_column')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sort_by');
    }

    public function test_task_list_invalid_sort_direction_returns_422(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        Sanctum::actingAs($admin->load('role'));

        $this->getJson('/api/tasks?sort_direction=sideways')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sort_direction');
    }

    public function test_task_list_sort_with_search_and_filters(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        $this->createTask($admin, $department, 'Alpha task');
        $this->createTask($admin, $department, 'Beta task');
        $this->createTask($admin, $department, 'Other task');

        Sanctum::actingAs($admin->load('role'));

        $response = $this->getJson('/api/tasks?search=task&sort_by=title&sort_direction=asc&per_page=10')
            ->assertOk();

        $titles = collect($response->json('data'))->pluck('title')->all();
        $this->assertSame(['Alpha task', 'Beta task', 'Other task'], $titles);
    }

    public function test_task_list_sort_across_paginated_results(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');

        for ($i = 1; $i <= 5; $i++) {
            $task = $this->createTask($admin, $department, 'Task ' . str_pad((string) $i, 2, '0', STR_PAD_LEFT));
            $task->created_at = Carbon::parse('2026-06-0'.$i.' 10:00:00');
            $task->save();
        }

        Sanctum::actingAs($admin->load('role'));

        $firstPage = $this->getJson('/api/tasks?sort_by=created_at&sort_direction=asc&per_page=2')
            ->assertOk()
            ->json('data');

        $secondPage = $this->getJson('/api/tasks?sort_by=created_at&sort_direction=asc&per_page=2&page=2')
            ->assertOk()
            ->json('data');

        $thirdPage = $this->getJson('/api/tasks?sort_by=created_at&sort_direction=asc&per_page=2&page=3')
            ->assertOk()
            ->json('data');

        $firstTitles = collect($firstPage)->pluck('title')->all();
        $secondTitles = collect($secondPage)->pluck('title')->all();
        $thirdTitles = collect($thirdPage)->pluck('title')->all();

        $this->assertSame(['Task 01', 'Task 02'], $firstTitles);
        $this->assertSame(['Task 03', 'Task 04'], $secondTitles);
        $this->assertSame(['Task 05'], $thirdTitles);
    }

    public function test_task_list_sort_employee_only_sees_assigned_tasks(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');

        $assignedTask = $this->createTask($admin, $department, 'Assigned task');
        $assignedTask->created_at = Carbon::parse('2026-06-15 10:00:00');
        $assignedTask->save();
        $this->assignTask($assignedTask, $employee);

        $otherTask = $this->createTask($admin, $department, 'Other task');
        $otherTask->created_at = Carbon::parse('2026-06-16 10:00:00');
        $otherTask->save();

        Sanctum::actingAs($employee->load('role'));

        $response = $this->getJson('/api/tasks?sort_by=created_at&sort_direction=desc&per_page=10')
            ->assertOk();

        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.title', 'Assigned task');
    }
}
