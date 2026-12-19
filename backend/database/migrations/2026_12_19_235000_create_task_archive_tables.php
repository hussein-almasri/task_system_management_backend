<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_archives', function (Blueprint $table): void {
            $table->id();
            $table->integer('source_task_id')->unique();
            $table->string('title');
            $table->text('description');
            $table->string('status', 20);
            $table->string('priority', 20);
            $table->dateTime('due_date')->nullable();

            $table->integer('source_created_by');
            $table->string('creator_name');
            $table->string('creator_email');
            $table->string('creator_role');

            $table->integer('source_department_id');
            $table->string('department_name');

            $table->timestamp('task_created_at')->nullable();
            $table->timestamp('task_updated_at')->nullable();
            $table->timestamp('task_deleted_at')->nullable();

            $table->integer('archiver_user_id');
            $table->string('archiver_name');
            $table->string('archiver_email');
            $table->string('archiver_role');
            $table->timestamp('archived_at')->useCurrent();

            $table->index(['source_department_id', 'archived_at', 'id'], 'task_archives_department_archived_index');
            $table->index(['archived_at', 'id'], 'task_archives_archived_index');
        });

        Schema::create('task_archive_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('task_archive_id')
                ->constrained('task_archives')
                ->cascadeOnDelete()
                ->restrictOnUpdate();
            $table->integer('source_history_id');
            $table->integer('source_task_id');
            $table->unsignedInteger('sequence');
            $table->integer('source_user_id');
            $table->string('actor_name');
            $table->string('actor_email');
            $table->string('actor_role');
            $table->string('action', 100);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->timestamp('event_created_at')->nullable();

            $table->unique(['task_archive_id', 'source_history_id'], 'task_archive_history_source_unique');
            $table->unique(['task_archive_id', 'sequence'], 'task_archive_history_sequence_unique');
        });

        Schema::create('task_archive_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('task_archive_id')
                ->constrained('task_archives')
                ->cascadeOnDelete()
                ->restrictOnUpdate();
            $table->integer('source_assignment_id');
            $table->integer('source_task_id');
            $table->integer('source_user_id');
            $table->string('assignee_name');
            $table->string('assignee_email');
            $table->string('assignee_role');
            $table->boolean('is_responsible');
            $table->timestamp('assigned_at')->nullable();

            $table->unique(['task_archive_id', 'source_assignment_id'], 'task_archive_assignments_source_unique');
        });

        Schema::create('task_archive_comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('task_archive_id')
                ->constrained('task_archives')
                ->cascadeOnDelete()
                ->restrictOnUpdate();
            $table->integer('source_comment_id');
            $table->integer('source_task_id');
            $table->integer('source_user_id');
            $table->string('author_name');
            $table->string('author_email');
            $table->string('author_role');
            $table->text('comment');
            $table->timestamp('comment_created_at')->nullable();
            $table->timestamp('comment_updated_at')->nullable();
            $table->timestamp('comment_deleted_at')->nullable();

            $table->unique(['task_archive_id', 'source_comment_id'], 'task_archive_comments_source_unique');
        });

        Schema::create('task_archive_attachments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('task_archive_id')
                ->constrained('task_archives')
                ->cascadeOnDelete()
                ->restrictOnUpdate();
            $table->integer('source_attachment_id');
            $table->integer('source_task_id');
            $table->integer('source_user_id');
            $table->string('uploader_name');
            $table->string('uploader_email');
            $table->string('uploader_role');
            $table->string('file_path', 500);
            $table->string('file_name');
            $table->string('file_type', 100)->nullable();
            $table->unsignedBigInteger('file_size')->nullable()->default(null);
            $table->timestamp('attachment_created_at')->nullable();

            // Allowed states: pending, completed, missing, failed, unsafe.
            // A varchar keeps the declaration portable across MariaDB and SQLite.
            $table->string('cleanup_status', 20)->default('pending');
            $table->unsignedInteger('cleanup_attempts')->default(0);
            $table->timestamp('cleanup_attempted_at')->nullable();
            $table->timestamp('cleanup_completed_at')->nullable();
            $table->text('last_cleanup_error')->nullable();

            $table->unique(['task_archive_id', 'source_attachment_id'], 'task_archive_attachments_source_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_archive_attachments');
        Schema::dropIfExists('task_archive_comments');
        Schema::dropIfExists('task_archive_assignments');
        Schema::dropIfExists('task_archive_history');
        Schema::dropIfExists('task_archives');
    }
};
