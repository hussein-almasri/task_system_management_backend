<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskArchive;
use App\Models\TaskAssignment;
use App\Models\TaskAttachment;
use App\Models\TaskComment;
use App\Models\TaskHistory;
use App\Models\User;
use App\Services\TaskArchiveService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TaskTrashArchiveApiTest extends TestCase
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

        $this->createOperationalSchema();
        $this->runMigration('2026_12_19_235000_create_task_archive_tables.php');
        $this->runMigration('2026_12_20_000000_make_task_archive_identity_snapshots_nullable.php');
    }

    public function test_trash_listing_is_role_scoped_deleted_only_and_paginated(): void
    {
        $departmentA = $this->createDepartment('Engineering');
        $departmentB = $this->createDepartment('Support');
        $admin = $this->createUser('admin', null);
        $managerA = $this->createUser('department_manager', $departmentA);
        $managerWithoutDepartment = $this->createUser('department_manager', null);
        $employee = $this->createUser('employee', $departmentA);
        $taskA = $this->createTask($admin, $departmentA, 'Engineering deleted', true);
        $this->createTask($admin, $departmentB, 'Support deleted', true);
        $activeTask = $this->createTask($admin, $departmentA, 'Still active');
        TaskAssignment::query()->create([
            'task_id' => $taskA->id,
            'user_id' => $employee->id,
            'is_responsible' => true,
        ]);

        for ($index = 0; $index < 15; $index++) {
            $this->createTask($admin, $departmentA, 'Engineering deleted '.$index, true);
        }

        Sanctum::actingAs($admin->load('role'));
        $this->getJson('/api/tasks/trash?per_page=3&page=2')
            ->assertOk()
            ->assertJsonPath('meta.total', 17)
            ->assertJsonPath('meta.per_page', 3)
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.deleted_at', fn ($value) => $value !== null);

        Sanctum::actingAs($managerA->load('role'));
        $this->getJson('/api/tasks/trash')
            ->assertOk()
            ->assertJsonPath('meta.total', 16)
            ->assertJsonMissing(['title' => 'Support deleted']);

        Sanctum::actingAs($managerWithoutDepartment->load('role'));
        $this->getJson('/api/tasks/trash')
            ->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonCount(0, 'data');

        Sanctum::actingAs($employee->load('role'));
        $this->getJson('/api/tasks/trash')->assertForbidden();

        $this->assertNull($activeTask->fresh()->deleted_at);
        $this->assertDatabaseHas('tasks', [
            'id' => $activeTask->id,
            'deleted_at' => null,
        ]);
    }

    public function test_trash_filters_and_returns_related_task_data(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null);
        $employee = $this->createUser('employee', $department);
        $task = $this->createTask($admin, $department, 'Find this item', true);
        TaskAssignment::query()->create([
            'task_id' => $task->id,
            'user_id' => $employee->id,
            'is_responsible' => true,
        ]);

        Sanctum::actingAs($admin->load('role'));
        $this->getJson('/api/tasks/trash?search=Find&status=pending')
            ->assertOk()
            ->assertJsonPath('data.0.id', $task->id)
            ->assertJsonPath('data.0.creator.id', $admin->id)
            ->assertJsonPath('data.0.department.id', $department->id)
            ->assertJsonPath('data.0.assignments.0.user.id', $employee->id)
            ->assertJsonPath('data.0.responsible_assignee.id', $employee->id)
            ->assertJsonPath('data.0.deleted_at', fn ($value) => $value !== null);
    }

    public function test_restore_is_transactional_records_history_and_preserves_dependents(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null);
        $employee = $this->createUser('employee', $department);
        $task = $this->createTask($admin, $department, 'Restore me', true);
        $deletedAt = $task->deleted_at->toDateTimeString();
        $assignment = TaskAssignment::query()->create([
            'task_id' => $task->id,
            'user_id' => $employee->id,
            'is_responsible' => true,
        ]);
        $comment = TaskComment::query()->create([
            'task_id' => $task->id,
            'user_id' => $employee->id,
            'comment' => 'Keep this comment.',
        ]);
        $comment->delete();
        $attachment = TaskAttachment::query()->create([
            'task_id' => $task->id,
            'user_id' => $employee->id,
            'file_path' => 'task-attachments/'.$task->id.'/document.pdf',
            'file_name' => 'document.pdf',
            'file_type' => 'application/pdf',
            'file_size' => 42,
        ]);
        $history = TaskHistory::query()->create([
            'task_id' => $task->id,
            'user_id' => $admin->id,
            'action' => 'task_updated',
            'old_value' => 'old',
            'new_value' => 'new',
        ]);
        DB::table('notifications')->insert([
            'user_id' => $employee->id,
            'task_id' => $task->id,
            'type' => 'task_assigned',
            'title' => 'Assigned',
            'message' => 'Task assigned.',
        ]);

        Sanctum::actingAs($admin->load('role'));
        $this->patchJson('/api/tasks/'.$task->id.'/restore')
            ->assertOk()
            ->assertJsonPath('data.id', $task->id);

        $this->assertNull($task->fresh()->deleted_at);
        $this->assertDatabaseHas('task_assignments', ['id' => $assignment->id]);
        $this->assertDatabaseHas('task_comments', [
            'id' => $comment->id,
            'deleted_at' => $comment->getRawOriginal('deleted_at'),
        ]);
        $this->assertDatabaseHas('task_attachments', ['id' => $attachment->id]);
        $this->assertDatabaseHas('task_history', ['id' => $history->id]);
        $this->assertDatabaseHas('notifications', ['task_id' => $task->id]);
        $this->assertDatabaseHas('task_history', [
            'task_id' => $task->id,
            'user_id' => $admin->id,
            'action' => 'task_restored',
            'old_value' => $deletedAt,
            'new_value' => 'restored',
        ]);
    }

    public function test_restore_enforces_department_access_and_refuses_active_or_archived_tasks(): void
    {
        $departmentA = $this->createDepartment('Engineering');
        $departmentB = $this->createDepartment('Support');
        $creator = $this->createUser('employee', $departmentA);
        $managerA = $this->createUser('department_manager', $departmentA);
        $managerB = $this->createUser('department_manager', $departmentB);
        $employee = $this->createUser('employee', $departmentA);
        $ownTask = $this->createTask($creator, $departmentA, 'Own task', true);
        $otherTask = $this->createTask($creator, $departmentB, 'Other department task', true);
        $activeTask = $this->createTask($creator, $departmentA, 'Active task');

        Sanctum::actingAs($managerA->load('role'));
        $this->patchJson('/api/tasks/'.$ownTask->id.'/restore')->assertOk();
        $this->patchJson('/api/tasks/'.$otherTask->id.'/restore')->assertNotFound();
        $this->patchJson('/api/tasks/'.$activeTask->id.'/restore')->assertUnprocessable();

        Sanctum::actingAs($managerB->load('role'));
        $this->patchJson('/api/tasks/'.$otherTask->id.'/restore')->assertOk();

        Sanctum::actingAs($employee->load('role'));
        $this->patchJson('/api/tasks/'.$activeTask->id.'/restore')->assertForbidden();

        $archiveCandidate = $this->createTask($creator, $departmentA, 'Archive before restore', true);
        Sanctum::actingAs($managerA->load('role'));
        $archived = $this->deleteJson('/api/tasks/'.$archiveCandidate->id.'/force')->assertOk();
        $archivedId = $archived->json('data.archive_id');
        $this->assertNotEmpty($archivedId);
        $this->patchJson('/api/tasks/'.$archiveCandidate->id.'/restore')->assertNotFound();
    }

    public function test_force_archive_delegates_to_service_and_repeats_only_for_authorized_callers(): void
    {
        $departmentA = $this->createDepartment('Engineering');
        $departmentB = $this->createDepartment('Support');
        $creator = $this->createUser('employee', $departmentA);
        $admin = $this->createUser('admin', null);
        $managerA = $this->createUser('department_manager', $departmentA);
        $managerB = $this->createUser('department_manager', $departmentB);
        $employee = $this->createUser('employee', $departmentA);
        $activeTask = $this->createTask($creator, $departmentA, 'Active task');
        $ownTask = $this->createTask($creator, $departmentA, 'Deleted task', true);
        $otherTask = $this->createTask($creator, $departmentB, 'Other deleted task', true);

        Sanctum::actingAs($admin->load('role'));
        $this->deleteJson('/api/tasks/'.$activeTask->id.'/force')->assertUnprocessable();
        $first = $this->deleteJson('/api/tasks/'.$ownTask->id.'/force')
            ->assertOk()
            ->assertJsonStructure(['message', 'data' => ['archive_id', 'archived_at']]);
        $archiveId = $first->json('data.archive_id');
        $this->assertDatabaseMissing('tasks', ['id' => $ownTask->id]);
        $this->assertDatabaseHas('task_archives', [
            'id' => $archiveId,
            'source_task_id' => $ownTask->id,
        ]);
        $this->deleteJson('/api/tasks/'.$ownTask->id.'/force')
            ->assertOk()
            ->assertJsonPath('data.archive_id', $archiveId);

        Sanctum::actingAs($managerA->load('role'));
        $this->deleteJson('/api/tasks/'.$otherTask->id.'/force')->assertNotFound();

        Sanctum::actingAs($managerB->load('role'));
        $managerArchive = $this->deleteJson('/api/tasks/'.$otherTask->id.'/force')
            ->assertOk()
            ->json('data.archive_id');
        $this->assertNotEmpty($managerArchive);

        Sanctum::actingAs($employee->load('role'));
        $this->deleteJson('/api/tasks/'.$activeTask->id.'/force')->assertForbidden();
        $this->deleteJson('/api/tasks/'.$ownTask->id.'/force')->assertForbidden();

        Sanctum::actingAs($managerB->load('role'));
        $this->deleteJson('/api/tasks/'.$ownTask->id.'/force')->assertNotFound();
    }

    public function test_archive_list_is_scoped_paginated_searchable_and_ordered(): void
    {
        $departmentA = $this->createDepartment('Engineering');
        $departmentB = $this->createDepartment('Support');
        $admin = $this->createUser('admin', null);
        $managerA = $this->createUser('department_manager', $departmentA);
        $managerWithoutDepartment = $this->createUser('department_manager', null);
        $employee = $this->createUser('employee', $departmentA);
        $older = $this->createArchive(81001, $departmentA, 'Searchable old', '2025-01-01 00:00:00');
        $newer = $this->createArchive(81002, $departmentA, 'Searchable new', '2025-02-01 00:00:00');
        $otherDepartmentArchive = $this->createArchive(
            81003,
            $departmentB,
            'Other department',
            '2025-03-01 00:00:00',
        );

        Sanctum::actingAs($admin->load('role'));
        $this->getJson('/api/task-archives?per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.id', $otherDepartmentArchive->id);

        Sanctum::actingAs($managerA->load('role'));
        $this->getJson('/api/task-archives?search=Searchable&per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $newer->id);

        Sanctum::actingAs($managerWithoutDepartment->load('role'));
        $this->getJson('/api/task-archives')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        Sanctum::actingAs($employee->load('role'));
        $this->getJson('/api/task-archives')->assertForbidden();

        $this->assertNotSame($older->id, $newer->id);
    }

    public function test_archive_details_include_snapshots_and_hide_storage_paths(): void
    {
        $department = $this->createDepartment('Engineering');
        $creator = $this->createUser('employee', $department);
        $manager = $this->createUser('department_manager', $department);
        $otherManager = $this->createUser('department_manager', $this->createDepartment('Support'));
        $task = $this->createTask($creator, $department, 'Complete archive snapshot', true);
        $history = TaskHistory::query()->create([
            'task_id' => $task->id,
            'user_id' => $creator->id,
            'action' => 'task_updated',
            'old_value' => 'before',
            'new_value' => 'after',
            'created_at' => '2025-01-01 12:00:00',
        ]);
        TaskAssignment::query()->create([
            'task_id' => $task->id,
            'user_id' => $manager->id,
            'is_responsible' => true,
            'assigned_at' => '2025-01-02 12:00:00',
        ]);
        $comment = TaskComment::query()->create([
            'task_id' => $task->id,
            'user_id' => $creator->id,
            'comment' => 'Preserved deleted comment.',
        ]);
        $comment->delete();
        TaskAttachment::query()->create([
            'task_id' => $task->id,
            'user_id' => $creator->id,
            'file_path' => 'C:\\private\\server\\document.pdf',
            'file_name' => 'document.pdf',
            'file_type' => 'application/pdf',
            'file_size' => 123,
        ]);

        $archive = app(TaskArchiveService::class)->archiveDeletedTask($task->id, $manager);
        $archive->attachments()->update([
            'last_cleanup_error' => 'Internal: C:\\private\\server\\document.pdf',
        ]);

        Sanctum::actingAs($manager->load('role'));
        $response = $this->getJson('/api/task-archives/'.$archive->id)
            ->assertOk()
            ->assertJsonPath('data.source_task_id', $task->id)
            ->assertJsonPath('data.history.0.source_history_id', $history->id)
            ->assertJsonPath('data.assignments.0.is_responsible', true)
            ->assertJsonPath('data.comments.0.comment', 'Preserved deleted comment.')
            ->assertJsonPath('data.comments.0.comment_deleted_at', fn ($value) => $value !== null)
            ->assertJsonPath('data.attachments.0.file_name', 'document.pdf')
            ->assertJsonPath('data.attachments.0.cleanup_status', 'pending')
            ->assertJsonMissingPath('data.attachments.0.file_path')
            ->assertJsonMissingPath('data.attachments.0.last_cleanup_error');

        $this->assertStringNotContainsString('C:\\private\\server', $response->getContent());

        Sanctum::actingAs($otherManager->load('role'));
        $this->getJson('/api/task-archives/'.$archive->id)->assertNotFound();
        $this->getJson('/api/task-archives/999999')->assertNotFound();
    }

    public function test_restore_and_force_archive_race_serialization_has_one_terminal_outcome(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null);
        $taskRestoredFirst = $this->createTask($admin, $department, 'Restore wins', true);
        $taskArchivedFirst = $this->createTask($admin, $department, 'Archive wins', true);

        Sanctum::actingAs($admin->load('role'));
        $this->patchJson('/api/tasks/'.$taskRestoredFirst->id.'/restore')->assertOk();
        $this->deleteJson('/api/tasks/'.$taskRestoredFirst->id.'/force')->assertUnprocessable();

        $this->deleteJson('/api/tasks/'.$taskArchivedFirst->id.'/force')->assertOk();
        $this->patchJson('/api/tasks/'.$taskArchivedFirst->id.'/restore')->assertNotFound();
        $this->assertDatabaseCount('task_archives', 1);
    }

    private function runMigration(string $file): void
    {
        $migration = require database_path('migrations/'.$file);
        $migration->up();
    }

    private function createOperationalSchema(): void
    {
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
            $table->foreign('role_id')->references('id')->on('roles');
            $table->foreign('department_id')->references('id')->on('department');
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
            $table->foreign('created_by')->references('id')->on('users');
            $table->foreign('department_id')->references('id')->on('department');
        });
        $schema->create('task_history', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('task_id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('action', 100);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->foreign('task_id')->references('id')->on('tasks');
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
        $schema->create('task_assignments', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('task_id');
            $table->unsignedInteger('user_id');
            $table->boolean('is_responsible')->default(false);
            $table->timestamp('assigned_at')->nullable();
            $table->foreign('task_id')->references('id')->on('tasks');
            $table->foreign('user_id')->references('id')->on('users');
        });
        $schema->create('task_comments', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('task_id');
            $table->unsignedInteger('user_id');
            $table->text('comment');
            $table->timestamps();
            $table->softDeletes();
            $table->foreign('task_id')->references('id')->on('tasks');
            $table->foreign('user_id')->references('id')->on('users');
        });
        $schema->create('task_attachments', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('task_id');
            $table->unsignedInteger('user_id');
            $table->string('file_path', 500);
            $table->string('file_name');
            $table->string('file_type', 100)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->foreign('task_id')->references('id')->on('tasks');
            $table->foreign('user_id')->references('id')->on('users');
        });
        $schema->create('notifications', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('task_id');
            $table->string('type', 50);
            $table->string('title');
            $table->text('message');
            $table->boolean('is_read')->default(false);
            $table->timestamp('created_at')->nullable();
        });
    }

    private function createDepartment(string $name): Department
    {
        return Department::query()->create(['name' => $name]);
    }

    private function createUser(string $roleName, ?Department $department): User
    {
        $role = Role::query()->firstOrCreate(['name' => $roleName]);
        $suffix = uniqid('', true);

        return User::query()->create([
            'name' => ucfirst(str_replace('_', ' ', $roleName)),
            'email' => $roleName.'-'.$suffix.'@example.test',
            'password' => Hash::make('fixture-password'),
            'status' => 'active',
            'role_id' => $role->id,
            'department_id' => $department?->id,
        ]);
    }

    private function createTask(User $creator, Department $department, string $title, bool $deleted = false): Task
    {
        $task = Task::query()->create([
            'title' => $title,
            'description' => 'Task description.',
            'status' => 'pending',
            'priority' => 'medium',
            'created_by' => $creator->id,
            'department_id' => $department->id,
        ]);

        if ($deleted) {
            $task->delete();
        }

        return Task::withTrashed()->with(['creator', 'department'])->findOrFail($task->id);
    }

    private function createArchive(int $sourceTaskId, Department $department, string $title, string $archivedAt): TaskArchive
    {
        return TaskArchive::query()->create([
            'source_task_id' => $sourceTaskId,
            'title' => $title,
            'description' => 'Snapshot description.',
            'status' => 'completed',
            'priority' => 'medium',
            'source_created_by' => 9001,
            'creator_name' => 'Snapshot creator',
            'creator_email' => 'creator@example.test',
            'creator_role' => 'employee',
            'source_department_id' => $department->id,
            'department_name' => $department->name,
            'archiver_user_id' => 9002,
            'archiver_name' => 'Snapshot archiver',
            'archiver_email' => 'archiver@example.test',
            'archiver_role' => 'admin',
            'archived_at' => $archivedAt,
        ]);
    }
}
