<?php

namespace Tests\Feature;

use App\Models\TaskArchive;
use App\Models\TaskArchiveAssignment;
use App\Models\TaskArchiveAttachment;
use App\Models\TaskArchiveComment;
use App\Models\TaskArchiveHistory;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TaskArchiveSchemaTest extends TestCase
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

        $migration = require database_path('migrations/2026_12_19_235000_create_task_archive_tables.php');
        $migration->up();
    }

    public function test_all_five_archive_tables_and_expected_columns_exist(): void
    {
        $expectedColumns = [
            'task_archives' => [
                'source_task_id', 'title', 'description', 'status', 'priority', 'due_date',
                'source_created_by', 'creator_name', 'creator_email', 'creator_role',
                'source_department_id', 'department_name', 'task_created_at', 'task_updated_at',
                'task_deleted_at', 'archiver_user_id', 'archiver_name', 'archiver_email',
                'archiver_role', 'archived_at',
            ],
            'task_archive_history' => [
                'task_archive_id', 'source_history_id', 'source_task_id', 'sequence',
                'source_user_id', 'actor_name', 'actor_email', 'actor_role', 'action',
                'old_value', 'new_value', 'event_created_at',
            ],
            'task_archive_assignments' => [
                'task_archive_id', 'source_assignment_id', 'source_task_id', 'source_user_id',
                'assignee_name', 'assignee_email', 'assignee_role', 'is_responsible', 'assigned_at',
            ],
            'task_archive_comments' => [
                'task_archive_id', 'source_comment_id', 'source_task_id', 'source_user_id',
                'author_name', 'author_email', 'author_role', 'comment', 'comment_created_at',
                'comment_updated_at', 'comment_deleted_at',
            ],
            'task_archive_attachments' => [
                'task_archive_id', 'source_attachment_id', 'source_task_id', 'source_user_id',
                'uploader_name', 'uploader_email', 'uploader_role', 'file_path', 'file_name',
                'file_type', 'file_size', 'attachment_created_at', 'cleanup_status',
                'cleanup_attempts', 'cleanup_attempted_at', 'cleanup_completed_at', 'last_cleanup_error',
            ],
        ];

        foreach ($expectedColumns as $table => $columns) {
            $this->assertTrue(Schema::hasTable($table));
            $this->assertTrue(Schema::hasColumns($table, $columns), "Missing expected columns from $table.");
        }

        $archiveColumns = DB::select("PRAGMA table_info('task_archives')");
        $deletedAtColumn = collect($archiveColumns)->firstWhere('name', 'task_deleted_at');
        $this->assertNotNull($deletedAtColumn);
        $this->assertSame(0, $deletedAtColumn->notnull);
    }

    public function test_source_task_id_is_unique_and_historical_ids_have_no_operational_foreign_keys(): void
    {
        $archive = TaskArchive::query()->create($this->archiveAttributes());

        $this->expectException(QueryException::class);
        TaskArchive::query()->create($this->archiveAttributes());
    }

    public function test_snapshots_are_independent_of_operational_task_user_and_department_rows(): void
    {
        $archive = TaskArchive::query()->create($this->archiveAttributes([
            'source_task_id' => 7654321,
            'source_created_by' => 7654322,
            'source_department_id' => 7654323,
            'archiver_user_id' => 7654324,
        ]));

        $this->assertDatabaseHas('task_archives', [
            'id' => $archive->id,
            'source_task_id' => 7654321,
            'source_created_by' => 7654322,
            'source_department_id' => 7654323,
            'archiver_user_id' => 7654324,
        ]);

        foreach (['task_archives', 'task_archive_history', 'task_archive_assignments', 'task_archive_comments', 'task_archive_attachments'] as $table) {
            $foreignKeys = DB::select("PRAGMA foreign_key_list('$table')");
            foreach ($foreignKeys as $foreignKey) {
                $this->assertSame('task_archives', $foreignKey->table);
            }
        }
    }

    public function test_archive_detail_foreign_keys_cascade_only_to_their_archive_header(): void
    {
        $archive = TaskArchive::query()->create($this->archiveAttributes());
        $history = $this->createHistory($archive);
        $assignment = $this->createAssignment($archive);
        $comment = $this->createComment($archive);
        $attachment = $this->createAttachment($archive);

        $this->assertSame($archive->id, $history->archive->id);
        $this->assertSame($archive->id, $assignment->archive->id);
        $this->assertSame($archive->id, $comment->archive->id);
        $this->assertSame($archive->id, $attachment->archive->id);
        $this->assertSame(1, $archive->history()->count());
        $this->assertSame(1, $archive->assignments()->count());
        $this->assertSame(1, $archive->comments()->count());
        $this->assertSame(1, $archive->attachments()->count());

        DB::table('task_archives')->where('id', $archive->id)->delete();

        $this->assertDatabaseCount('task_archive_history', 0);
        $this->assertDatabaseCount('task_archive_assignments', 0);
        $this->assertDatabaseCount('task_archive_comments', 0);
        $this->assertDatabaseCount('task_archive_attachments', 0);
    }

    public function test_cleanup_tracking_defaults_to_pending_and_zero_attempts(): void
    {
        $archive = TaskArchive::query()->create($this->archiveAttributes());
        $attachment = $this->createAttachment($archive)->refresh();

        $this->assertSame(TaskArchiveAttachment::CLEANUP_PENDING, $attachment->cleanup_status);
        $this->assertSame(0, $attachment->cleanup_attempts);
        $this->assertContains($attachment->cleanup_status, TaskArchiveAttachment::CLEANUP_STATUSES);
    }

    private function archiveAttributes(array $overrides = []): array
    {
        return array_merge([
            'source_task_id' => 1234,
            'title' => 'Archived task',
            'description' => 'Task snapshot description.',
            'status' => 'completed',
            'priority' => 'high',
            'due_date' => null,
            'source_created_by' => 2345,
            'creator_name' => 'Snapshot Creator',
            'creator_email' => 'creator@example.test',
            'creator_role' => 'admin',
            'source_department_id' => 3456,
            'department_name' => 'Snapshot Department',
            'task_created_at' => '2026-01-01 10:00:00',
            'task_updated_at' => '2026-01-02 10:00:00',
            'task_deleted_at' => '2026-01-03 10:00:00',
            'archiver_user_id' => 4567,
            'archiver_name' => 'Snapshot Archiver',
            'archiver_email' => 'archiver@example.test',
            'archiver_role' => 'admin',
            'archived_at' => '2026-01-04 10:00:00',
        ], $overrides);
    }

    private function createHistory(TaskArchive $archive): TaskArchiveHistory
    {
        return $archive->history()->create([
            'source_history_id' => 111,
            'source_task_id' => $archive->source_task_id,
            'sequence' => 1,
            'source_user_id' => 222,
            'actor_name' => 'History Actor',
            'actor_email' => 'history@example.test',
            'actor_role' => 'admin',
            'action' => 'task_created',
            'old_value' => null,
            'new_value' => '{"title":"Archived task"}',
            'event_created_at' => '2026-01-01 10:00:00',
        ]);
    }

    private function createAssignment(TaskArchive $archive): TaskArchiveAssignment
    {
        return $archive->assignments()->create([
            'source_assignment_id' => 112,
            'source_task_id' => $archive->source_task_id,
            'source_user_id' => 223,
            'assignee_name' => 'Archived Assignee',
            'assignee_email' => 'assignee@example.test',
            'assignee_role' => 'employee',
            'is_responsible' => true,
            'assigned_at' => '2026-01-01 11:00:00',
        ]);
    }

    private function createComment(TaskArchive $archive): TaskArchiveComment
    {
        return $archive->comments()->create([
            'source_comment_id' => 113,
            'source_task_id' => $archive->source_task_id,
            'source_user_id' => 224,
            'author_name' => 'Archived Commenter',
            'author_email' => 'commenter@example.test',
            'author_role' => 'employee',
            'comment' => 'Archived comment body.',
            'comment_created_at' => '2026-01-01 12:00:00',
            'comment_updated_at' => '2026-01-01 12:30:00',
            'comment_deleted_at' => '2026-01-02 12:00:00',
        ]);
    }

    private function createAttachment(TaskArchive $archive): TaskArchiveAttachment
    {
        return $archive->attachments()->create([
            'source_attachment_id' => 114,
            'source_task_id' => $archive->source_task_id,
            'source_user_id' => 225,
            'uploader_name' => 'Archived Uploader',
            'uploader_email' => 'uploader@example.test',
            'uploader_role' => 'employee',
            'file_path' => 'task-attachments/1234/00000000-0000-4000-8000-000000000000.pdf',
            'file_name' => 'document.pdf',
            'file_type' => 'application/pdf',
            'file_size' => 2048,
            'attachment_created_at' => '2026-01-01 13:00:00',
        ]);
    }
}
