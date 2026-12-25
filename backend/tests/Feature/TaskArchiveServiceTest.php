<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskArchive;
use App\Models\TaskArchiveAttachment;
use App\Models\TaskArchiveHistory;
use App\Models\TaskAssignment;
use App\Models\TaskAttachment;
use App\Models\TaskComment;
use App\Models\TaskHistory;
use App\Models\User;
use App\Services\TaskArchiveAccess;
use App\Services\TaskArchiveService;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class TaskArchiveServiceTest extends TestCase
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

    public function test_archives_complete_snapshot_then_removes_operational_rows_without_touching_files(): void
    {
        Storage::fake('local');
        $department = $this->createDepartment('Engineering');
        $creator = $this->createUser('employee', $department);
        $assignee = $this->createUser('department_manager', $department);
        $archiver = $this->createUser('admin', null);
        $task = $this->createDeletedTask($creator, $department);

        $historyLater = $this->createHistory($task, $assignee, '2024-02-02 09:00:00', 'later');
        $historyEarlier = $this->createHistory($task, $creator, '2024-02-01 09:00:00', 'earlier');
        $historySameTime = $this->createHistory($task, $assignee, '2024-02-01 09:00:00', 'same-time');

        $assignment = TaskAssignment::query()->create([
            'task_id' => $task->id,
            'user_id' => $assignee->id,
            'is_responsible' => true,
            'assigned_at' => '2024-01-03 10:11:12',
        ]);

        $deletedComment = TaskComment::query()->create([
            'task_id' => $task->id,
            'user_id' => $assignee->id,
            'comment' => 'A soft-deleted comment.',
        ]);
        $deletedComment->delete();
        $deletedCommentAt = DB::table('task_comments')->where('id', $deletedComment->id)->value('deleted_at');
        $activeComment = TaskComment::query()->create([
            'task_id' => $task->id,
            'user_id' => $creator->id,
            'comment' => 'A retained comment.',
        ]);

        $filePath = 'task-attachments/'.$task->id.'/source-document.pdf';
        Storage::disk('local')->put($filePath, 'physical attachment stays unchanged');
        $attachment = TaskAttachment::query()->create([
            'task_id' => $task->id,
            'user_id' => $assignee->id,
            'file_path' => $filePath,
            'file_name' => 'source-document.pdf',
            'file_type' => 'application/pdf',
            'file_size' => 37,
            'created_at' => '2024-01-04 11:12:13',
        ]);

        DB::table('notifications')->insert([
            'user_id' => $assignee->id,
            'task_id' => $task->id,
            'type' => 'task_assigned',
            'title' => 'Assigned',
            'message' => 'A task was assigned.',
            'is_read' => false,
            'created_at' => '2024-01-05 12:13:14',
        ]);

        $archive = app(TaskArchiveService::class)->archiveDeletedTask($task->id, $archiver);

        $this->assertSame($task->id, $archive->source_task_id);
        $this->assertSame('Snapshot task', $archive->title);
        $this->assertSame('Complete task description.', $archive->description);
        $this->assertSame('completed', $archive->status);
        $this->assertSame('urgent', $archive->priority);
        $this->assertSame('2025-02-03 14:15:00', $archive->getRawOriginal('due_date'));
        $this->assertSame($creator->id, $archive->source_created_by);
        $this->assertSame($creator->name, $archive->creator_name);
        $this->assertSame($creator->email, $archive->creator_email);
        $this->assertSame('employee', $archive->creator_role);
        $this->assertSame($department->id, $archive->source_department_id);
        $this->assertSame('Engineering', $archive->department_name);
        $this->assertSame('2020-01-02 03:04:05', $archive->getRawOriginal('task_created_at'));
        $this->assertSame('2020-02-03 04:05:06', $archive->getRawOriginal('task_updated_at'));
        $this->assertSame('2020-03-04 05:06:07', $archive->getRawOriginal('task_deleted_at'));
        $this->assertSame($archiver->id, $archive->archiver_user_id);
        $this->assertSame($archiver->name, $archive->archiver_name);
        $this->assertSame($archiver->email, $archive->archiver_email);
        $this->assertSame('admin', $archive->archiver_role);
        $this->assertNotNull($archive->archived_at);

        $archivedHistory = $archive->history()->orderBy('sequence')->get();
        $archivedSourceIds = $archivedHistory->pluck('source_history_id')->all();
        $manualSourceIds = [$historyEarlier->id, $historySameTime->id, $historyLater->id];

        // TaskObserver also records the `created` and `deleted` events, so the
        // snapshot holds five rows. The manually created rows must still be
        // archived in their chronological relative order.
        $this->assertCount(5, $archivedHistory);
        $this->assertSame(
            $manualSourceIds,
            array_values(array_intersect($archivedSourceIds, $manualSourceIds)),
        );
        $this->assertSame(
            range(1, count($archivedSourceIds)),
            $archivedHistory->pluck('sequence')->all(),
        );
        $this->assertSame('earlier', $archivedHistory[0]->new_value);
        $this->assertSame($creator->id, $archivedHistory[0]->source_user_id);
        $this->assertSame($creator->name, $archivedHistory[0]->actor_name);
        $this->assertSame('same-time', $archivedHistory[1]->new_value);

        $archivedAssignment = $archive->assignments()->sole();
        $this->assertSame($assignment->id, $archivedAssignment->source_assignment_id);
        $this->assertSame($assignee->id, $archivedAssignment->source_user_id);
        $this->assertSame($assignee->name, $archivedAssignment->assignee_name);
        $this->assertTrue($archivedAssignment->is_responsible);
        $this->assertSame('2024-01-03 10:11:12', $archivedAssignment->getRawOriginal('assigned_at'));

        $archivedComments = $archive->comments()->orderBy('source_comment_id')->get();
        $this->assertCount(2, $archivedComments);
        $this->assertSame($deletedComment->id, $archivedComments[0]->source_comment_id);
        $this->assertSame('A soft-deleted comment.', $archivedComments[0]->comment);
        $this->assertSame($deletedCommentAt, $archivedComments[0]->getRawOriginal('comment_deleted_at'));
        $this->assertSame($activeComment->id, $archivedComments[1]->source_comment_id);
        $this->assertNull($archivedComments[1]->comment_deleted_at);

        $archivedAttachment = $archive->attachments()->sole();
        $this->assertSame($attachment->id, $archivedAttachment->source_attachment_id);
        $this->assertSame($assignee->id, $archivedAttachment->source_user_id);
        $this->assertSame($assignee->name, $archivedAttachment->uploader_name);
        $this->assertSame($filePath, $archivedAttachment->file_path);
        $this->assertSame('source-document.pdf', $archivedAttachment->file_name);
        $this->assertSame('application/pdf', $archivedAttachment->file_type);
        $this->assertSame(37, $archivedAttachment->file_size);
        $this->assertSame('2024-01-04 11:12:13', $archivedAttachment->getRawOriginal('attachment_created_at'));
        $this->assertSame(TaskArchiveAttachment::CLEANUP_PENDING, $archivedAttachment->cleanup_status);
        $this->assertSame(0, $archivedAttachment->cleanup_attempts);

        foreach (['tasks', 'task_assignments', 'task_comments', 'notifications', 'task_attachments', 'task_history'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), "$table should be empty after archival.");
        }
        Storage::disk('local')->assertExists($filePath);
        $this->assertSame('physical attachment stays unchanged', Storage::disk('local')->get($filePath));

        DB::table('users')->delete();
        DB::table('department')->delete();
        $unlinkedArchive = TaskArchive::query()
            ->with(['history', 'assignments', 'comments', 'attachments'])
            ->findOrFail($archive->id);
        $this->assertSame($creator->id, $unlinkedArchive->source_created_by);
        $this->assertSame('Engineering', $unlinkedArchive->department_name);
        // Three manually created rows plus the observer's `created`/`deleted` rows.
        $this->assertCount(5, $unlinkedArchive->history);
        $this->assertCount(1, $unlinkedArchive->assignments);
        $this->assertCount(2, $unlinkedArchive->comments);
        $this->assertCount(1, $unlinkedArchive->attachments);
    }

    public function test_missing_identity_rows_preserve_source_ids_and_store_null_snapshots(): void
    {
        $department = $this->createDepartment('Historical department');
        $creator = $this->createUser('employee', $department);
        $actor = $this->createUser('employee', $department);
        $assignee = $this->createUser('employee', $department);
        $commenter = $this->createUser('employee', $department);
        $uploader = $this->createUser('employee', $department);
        $archiver = $this->createUser('admin', null)->load('role');
        $task = $this->createDeletedTask($creator, $department);
        $history = $this->createHistory($task, $actor, '2024-01-01 00:00:00', 'historic');
        $assignment = TaskAssignment::query()->create([
            'task_id' => $task->id,
            'user_id' => $assignee->id,
            'is_responsible' => false,
        ]);
        $comment = TaskComment::query()->create([
            'task_id' => $task->id,
            'user_id' => $commenter->id,
            'comment' => 'Historic author.',
        ]);
        $attachment = TaskAttachment::query()->create([
            'task_id' => $task->id,
            'user_id' => $uploader->id,
            'file_path' => 'historical/path.pdf',
            'file_name' => 'path.pdf',
            'file_type' => 'application/pdf',
            'file_size' => 10,
        ]);

        DB::statement('PRAGMA foreign_keys = OFF');
        DB::table('users')->whereIn('id', [
            $creator->id,
            $actor->id,
            $assignee->id,
            $commenter->id,
            $uploader->id,
            $archiver->id,
        ])->delete();
        DB::table('department')->where('id', $department->id)->delete();
        DB::statement('PRAGMA foreign_keys = ON');

        $archive = app(TaskArchiveService::class)->archiveDeletedTask($task->id, $archiver);

        $this->assertSame($creator->id, $archive->source_created_by);
        $this->assertNull($archive->creator_name);
        $this->assertNull($archive->creator_email);
        $this->assertNull($archive->creator_role);
        $this->assertSame($department->id, $archive->source_department_id);
        $this->assertNull($archive->department_name);
        $this->assertSame($archiver->id, $archive->archiver_user_id);
        $this->assertNull($archive->archiver_name);
        $this->assertNull($archive->archiver_email);
        $this->assertNull($archive->archiver_role);

        $archivedHistory = $archive->history()
            ->where('source_history_id', $history->id)
            ->sole();
        $this->assertSame($history->id, $archivedHistory->source_history_id);
        $this->assertSame($actor->id, $archivedHistory->source_user_id);
        $this->assertNull($archivedHistory->actor_name);
        $this->assertNull($archivedHistory->actor_email);
        $this->assertNull($archivedHistory->actor_role);

        $archivedAssignment = $archive->assignments()->sole();
        $this->assertSame($assignment->id, $archivedAssignment->source_assignment_id);
        $this->assertSame($assignee->id, $archivedAssignment->source_user_id);
        $this->assertNull($archivedAssignment->assignee_name);
        $this->assertNull($archivedAssignment->assignee_email);
        $this->assertNull($archivedAssignment->assignee_role);

        $archivedComment = $archive->comments()->sole();
        $this->assertSame($comment->id, $archivedComment->source_comment_id);
        $this->assertSame($commenter->id, $archivedComment->source_user_id);
        $this->assertNull($archivedComment->author_name);
        $this->assertNull($archivedComment->author_email);
        $this->assertNull($archivedComment->author_role);

        $archivedAttachment = $archive->attachments()->sole();
        $this->assertSame($attachment->id, $archivedAttachment->source_attachment_id);
        $this->assertSame($uploader->id, $archivedAttachment->source_user_id);
        $this->assertNull($archivedAttachment->uploader_name);
        $this->assertNull($archivedAttachment->uploader_email);
        $this->assertNull($archivedAttachment->uploader_role);
    }

    public function test_active_tasks_are_rejected_without_creating_an_archive(): void
    {
        $department = $this->createDepartment('Engineering');
        $creator = $this->createUser('employee', $department);
        $archiver = $this->createUser('admin', null);
        $task = $this->createTask($creator, $department);

        try {
            app(TaskArchiveService::class)->archiveDeletedTask($task->id, $archiver);
            $this->fail('An active task must not be archived.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('task', $exception->errors());
        }

        $this->assertDatabaseCount('task_archives', 0);
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'deleted_at' => null]);
    }

    public function test_snapshot_failure_rolls_back_header_and_preserves_operational_rows(): void
    {
        $fixture = $this->createTaskWithDependents();
        TaskArchiveHistory::creating(function (): void {
            throw new RuntimeException('Injected snapshot failure.');
        });

        try {
            app(TaskArchiveService::class)->archiveDeletedTask($fixture['task']->id, $fixture['archiver']);
            $this->fail('The injected snapshot failure should propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Injected snapshot failure.', $exception->getMessage());
        }

        $this->assertDatabaseCount('task_archives', 0);
        $this->assertOriginalTaskAndDependentsRemain($fixture);
    }

    public function test_deletion_failure_rolls_back_snapshots_and_restores_all_operational_rows(): void
    {
        $fixture = $this->createTaskWithDependents();
        $taskId = $fixture['task']->id;
        Task::forceDeleting(function (Task $task) use ($taskId): void {
            if ((int) $task->id === $taskId) {
                throw new RuntimeException('Injected deletion failure.');
            }
        });

        try {
            app(TaskArchiveService::class)->archiveDeletedTask($taskId, $fixture['archiver']);
            $this->fail('The injected deletion failure should propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Injected deletion failure.', $exception->getMessage());
        }

        $this->assertDatabaseCount('task_archives', 0);
        $this->assertOriginalTaskAndDependentsRemain($fixture);
    }

    public function test_repeated_archive_requests_return_existing_snapshot_and_unique_constraint_remains_enforced(): void
    {
        $department = $this->createDepartment('Engineering');
        $creator = $this->createUser('employee', $department);
        $archiver = $this->createUser('admin', null);
        $task = $this->createDeletedTask($creator, $department);
        $service = app(TaskArchiveService::class);

        $first = $service->archiveDeletedTask($task->id, $archiver);
        $second = $service->archiveDeletedTask($task->id, $archiver);

        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('task_archives', 1);

        $duplicate = $this->archiveAttributes($first->source_task_id, $department->id);
        $this->expectException(QueryException::class);
        TaskArchive::query()->create($duplicate);
    }

    public function test_archive_access_scopes_admin_manager_null_department_and_employee_queries(): void
    {
        $departmentA = $this->createDepartment('Engineering');
        $departmentB = $this->createDepartment('Support');
        $admin = $this->createUser('admin', null);
        $managerA = $this->createUser('department_manager', $departmentA);
        $managerWithoutDepartment = $this->createUser('department_manager', null);
        $employee = $this->createUser('employee', $departmentA);
        $archiveA = TaskArchive::query()->create($this->archiveAttributes(8001, $departmentA->id));
        $archiveB = TaskArchive::query()->create($this->archiveAttributes(8002, $departmentB->id));
        $access = app(TaskArchiveAccess::class);

        $this->assertSame(
            [$archiveA->id, $archiveB->id],
            $access->scopeViewableArchives(TaskArchive::query(), $admin)->orderBy('id')->pluck('id')->all(),
        );
        $this->assertSame(
            [$archiveA->id],
            $access->scopeViewableArchives(TaskArchive::query(), $managerA)->orderBy('id')->pluck('id')->all(),
        );
        $this->assertSame(
            [],
            $access->scopeViewableArchives(TaskArchive::query(), $managerWithoutDepartment)->pluck('id')->all(),
        );
        $this->assertSame(
            [],
            $access->scopeViewableArchives(TaskArchive::query(), $employee)->pluck('id')->all(),
        );

        $access->ensureViewableTo($admin, $archiveB);
        $access->ensureViewableTo($managerA, $archiveA);
        $this->assertNotFound(fn () => $access->ensureViewableTo($managerA, $archiveB));
        $this->assertNotFound(fn () => $access->ensureViewableTo($managerWithoutDepartment, $archiveA));
        $this->assertNotFound(fn () => $access->ensureViewableTo($employee, $archiveA));
    }

    public function test_service_authorizes_new_and_duplicate_archives_by_snapshot_department(): void
    {
        $departmentA = $this->createDepartment('Engineering');
        $departmentB = $this->createDepartment('Support');
        $creatorA = $this->createUser('employee', $departmentA);
        $creatorB = $this->createUser('employee', $departmentB);
        $managerA = $this->createUser('department_manager', $departmentA);
        $managerB = $this->createUser('department_manager', $departmentB);
        $managerWithoutDepartment = $this->createUser('department_manager', null);
        $employee = $this->createUser('employee', $departmentA);
        $admin = $this->createUser('admin', null);
        $taskA = $this->createDeletedTask($creatorA, $departmentA);
        $taskB = $this->createDeletedTask($creatorB, $departmentB);
        $service = app(TaskArchiveService::class);

        $archiveA = $service->archiveDeletedTask($taskA->id, $managerA);
        $this->assertNotFound(fn () => $service->archiveDeletedTask($taskB->id, $managerA));
        $archiveB = $service->archiveDeletedTask($taskB->id, $admin);
        $this->assertSame($archiveB->id, $service->archiveDeletedTask($taskB->id, $managerB)->id);
        $this->assertSame($archiveA->id, $service->archiveDeletedTask($taskA->id, $admin)->id);
        $this->assertNotFound(fn () => $service->archiveDeletedTask($taskB->id, $managerA));
        $this->assertNotFound(fn () => $service->archiveDeletedTask($taskB->id, $managerWithoutDepartment));
        $this->assertNotFound(fn () => $service->archiveDeletedTask($taskB->id, $employee));

        $taskC = $this->createDeletedTask($creatorA, $departmentA);
        $archiveC = TaskArchive::query()->create($this->archiveAttributes($taskC->id, $departmentB->id));
        $this->assertSame($archiveC->id, $service->archiveDeletedTask($taskC->id, $managerB)->id);
        $this->assertNotFound(fn () => $service->archiveDeletedTask($taskC->id, $managerA));

        $this->assertDatabaseCount('task_archives', 3);
    }

    public function test_only_approved_identity_snapshot_columns_are_nullable(): void
    {
        $nullableColumns = [
            'task_archives' => [
                'creator_name', 'creator_email', 'creator_role', 'department_name',
                'archiver_name', 'archiver_email', 'archiver_role',
            ],
            'task_archive_history' => ['actor_name', 'actor_email', 'actor_role'],
            'task_archive_assignments' => ['assignee_name', 'assignee_email', 'assignee_role'],
            'task_archive_comments' => ['author_name', 'author_email', 'author_role'],
            'task_archive_attachments' => ['uploader_name', 'uploader_email', 'uploader_role'],
        ];

        foreach ($nullableColumns as $table => $columns) {
            $definitions = collect(DB::select("PRAGMA table_info('$table')"))->keyBy('name');

            foreach ($columns as $column) {
                $this->assertSame(0, $definitions[$column]->notnull, "$table.$column should be nullable.");
            }
        }

        $requiredColumns = [
            'task_archives' => ['source_task_id', 'title', 'archived_at'],
            'task_archive_history' => ['source_history_id', 'source_task_id', 'source_user_id', 'sequence'],
            'task_archive_assignments' => ['source_assignment_id', 'source_task_id', 'source_user_id'],
            'task_archive_comments' => ['source_comment_id', 'source_task_id', 'source_user_id'],
            'task_archive_attachments' => ['source_attachment_id', 'source_task_id', 'source_user_id'],
        ];

        foreach ($requiredColumns as $table => $columns) {
            $definitions = collect(DB::select("PRAGMA table_info('$table')"))->keyBy('name');

            foreach ($columns as $column) {
                $this->assertSame(1, $definitions[$column]->notnull, "$table.$column must remain required.");
            }
        }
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
            $table->foreign('role_id')->references('id')->on('roles')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('department_id')->references('id')->on('department')->restrictOnDelete()->restrictOnUpdate();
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
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('department_id')->references('id')->on('department')->restrictOnDelete()->restrictOnUpdate();
        });

        $schema->create('task_assignments', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('task_id');
            $table->unsignedInteger('user_id');
            $table->boolean('is_responsible')->default(false);
            $table->timestamp('assigned_at')->nullable()->useCurrent();
            $table->unique(['task_id', 'user_id']);
            $table->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
        });

        $schema->create('task_history', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('task_id');
            $table->unsignedInteger('user_id');
            $table->string('action', 100);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->timestamp('created_at')->nullable()->useCurrent();
            $table->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
        });

        $schema->create('notifications', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('task_id');
            $table->string('type', 50);
            $table->string('title');
            $table->text('message');
            $table->boolean('is_read')->default(false);
            $table->timestamp('created_at')->nullable()->useCurrent();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete()->restrictOnUpdate();
        });

        $schema->create('task_comments', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('task_id');
            $table->unsignedInteger('user_id');
            $table->text('comment');
            $table->timestamps();
            $table->softDeletes();
            $table->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
        });

        $schema->create('task_attachments', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('task_id');
            $table->unsignedInteger('user_id');
            $table->string('file_path', 500);
            $table->string('file_name');
            $table->string('file_type', 100)->nullable();
            $table->unsignedBigInteger('file_size')->nullable()->default(null);
            $table->timestamp('created_at')->nullable()->useCurrent();
            $table->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
        });
    }

    private function createDepartment(string $name): Department
    {
        return Department::query()->create(['name' => $name]);
    }

    private function createUser(string $roleName, ?Department $department): User
    {
        $role = Role::query()->firstOrCreate(
            ['name' => $roleName],
            ['description' => $roleName],
        );
        $email = $roleName.'-'.uniqid('', true).'@example.test';

        return User::query()->create([
            'name' => ucfirst(str_replace('_', ' ', $roleName)).' User',
            'email' => $email,
            'password' => Hash::make('password'),
            'status' => 'active',
            'role_id' => $role->id,
            'department_id' => $department?->id,
        ]);
    }

    private function createTask(User $creator, Department $department): Task
    {
        return Task::query()->create([
            'title' => 'Snapshot task',
            'description' => 'Complete task description.',
            'status' => 'completed',
            'priority' => 'urgent',
            'due_date' => '2025-02-03 14:15:00',
            'created_by' => $creator->id,
            'department_id' => $department->id,
        ]);
    }

    private function createDeletedTask(User $creator, Department $department): Task
    {
        $task = $this->createTask($creator, $department);
        DB::table('tasks')->where('id', $task->id)->update([
            'created_at' => '2020-01-02 03:04:05',
            'updated_at' => '2020-02-03 04:05:06',
        ]);
        $task = Task::query()->findOrFail($task->id);
        $task->delete();
        DB::table('tasks')->where('id', $task->id)->update([
            'updated_at' => '2020-02-03 04:05:06',
            'deleted_at' => '2020-03-04 05:06:07',
        ]);

        return Task::withTrashed()->findOrFail($task->id);
    }

    private function createHistory(Task $task, User $actor, string $createdAt, string $newValue): TaskHistory
    {
        return TaskHistory::query()->create([
            'task_id' => $task->id,
            'user_id' => $actor->id,
            'action' => 'task_updated',
            'old_value' => 'old',
            'new_value' => $newValue,
            'created_at' => $createdAt,
        ]);
    }

    private function createTaskWithDependents(): array
    {
        $department = $this->createDepartment('Engineering');
        $creator = $this->createUser('employee', $department);
        $archiver = $this->createUser('admin', null);
        $task = $this->createDeletedTask($creator, $department);
        $history = $this->createHistory($task, $creator, '2024-01-01 00:00:00', 'change');
        $assignment = TaskAssignment::query()->create([
            'task_id' => $task->id,
            'user_id' => $creator->id,
            'is_responsible' => true,
        ]);
        $comment = TaskComment::query()->create([
            'task_id' => $task->id,
            'user_id' => $creator->id,
            'comment' => 'Retain on rollback.',
        ]);
        $comment->delete();
        $attachment = TaskAttachment::query()->create([
            'task_id' => $task->id,
            'user_id' => $creator->id,
            'file_path' => 'rollback/document.pdf',
            'file_name' => 'document.pdf',
            'file_type' => 'application/pdf',
            'file_size' => 12,
        ]);
        DB::table('notifications')->insert([
            'user_id' => $creator->id,
            'task_id' => $task->id,
            'type' => 'task_assigned',
            'title' => 'Assigned',
            'message' => 'A task was assigned.',
            'is_read' => false,
        ]);

        return compact('task', 'archiver', 'history', 'assignment', 'comment', 'attachment');
    }

    private function assertOriginalTaskAndDependentsRemain(array $fixture): void
    {
        $this->assertDatabaseHas('tasks', [
            'id' => $fixture['task']->id,
            'deleted_at' => '2020-03-04 05:06:07',
        ]);
        $this->assertDatabaseHas('task_history', ['id' => $fixture['history']->id]);
        $this->assertDatabaseHas('task_assignments', ['id' => $fixture['assignment']->id]);
        $this->assertDatabaseHas('task_comments', [
            'id' => $fixture['comment']->id,
            'deleted_at' => $fixture['comment']->getRawOriginal('deleted_at'),
        ]);
        $this->assertDatabaseHas('task_attachments', ['id' => $fixture['attachment']->id]);
        $this->assertDatabaseCount('notifications', 1);
    }

    private function archiveAttributes(int $sourceTaskId, int $departmentId): array
    {
        return [
            'source_task_id' => $sourceTaskId,
            'title' => 'Archived task '.$sourceTaskId,
            'description' => 'A standalone snapshot.',
            'status' => 'completed',
            'priority' => 'medium',
            'source_created_by' => 9001,
            'creator_name' => 'Snapshot creator',
            'creator_email' => 'creator@example.test',
            'creator_role' => 'employee',
            'source_department_id' => $departmentId,
            'department_name' => 'Snapshot department',
            'task_deleted_at' => '2024-01-01 00:00:00',
            'archiver_user_id' => 9002,
            'archiver_name' => 'Snapshot archiver',
            'archiver_email' => 'archiver@example.test',
            'archiver_role' => 'admin',
            'archived_at' => '2024-01-02 00:00:00',
        ];
    }

    private function assertNotFound(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected the resource to be inaccessible.');
        } catch (NotFoundHttpException) {
            $this->assertTrue(true);
        }
    }
}
