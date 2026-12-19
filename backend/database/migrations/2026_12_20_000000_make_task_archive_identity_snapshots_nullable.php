<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_archives', function (Blueprint $table): void {
            $table->string('creator_name')->nullable()->change();
            $table->string('creator_email')->nullable()->change();
            $table->string('creator_role')->nullable()->change();
            $table->string('department_name')->nullable()->change();
            $table->string('archiver_name')->nullable()->change();
            $table->string('archiver_email')->nullable()->change();
            $table->string('archiver_role')->nullable()->change();
        });

        Schema::table('task_archive_history', function (Blueprint $table): void {
            $table->string('actor_name')->nullable()->change();
            $table->string('actor_email')->nullable()->change();
            $table->string('actor_role')->nullable()->change();
        });

        Schema::table('task_archive_assignments', function (Blueprint $table): void {
            $table->string('assignee_name')->nullable()->change();
            $table->string('assignee_email')->nullable()->change();
            $table->string('assignee_role')->nullable()->change();
        });

        Schema::table('task_archive_comments', function (Blueprint $table): void {
            $table->string('author_name')->nullable()->change();
            $table->string('author_email')->nullable()->change();
            $table->string('author_role')->nullable()->change();
        });

        Schema::table('task_archive_attachments', function (Blueprint $table): void {
            $table->string('uploader_name')->nullable()->change();
            $table->string('uploader_email')->nullable()->change();
            $table->string('uploader_role')->nullable()->change();
        });
    }

    public function down(): void
    {
        $identityColumns = [
            'task_archives' => [
                'creator_name', 'creator_email', 'creator_role', 'department_name',
                'archiver_name', 'archiver_email', 'archiver_role',
            ],
            'task_archive_history' => ['actor_name', 'actor_email', 'actor_role'],
            'task_archive_assignments' => ['assignee_name', 'assignee_email', 'assignee_role'],
            'task_archive_comments' => ['author_name', 'author_email', 'author_role'],
            'task_archive_attachments' => ['uploader_name', 'uploader_email', 'uploader_role'],
        ];

        foreach ($identityColumns as $table => $columns) {
            foreach ($columns as $column) {
                if (DB::table($table)->whereNull($column)->exists()) {
                    throw new RuntimeException(
                        "Cannot make {$table}.{$column} required while null snapshots exist.",
                    );
                }
            }
        }

        Schema::table('task_archive_attachments', function (Blueprint $table): void {
            $table->string('uploader_name')->change();
            $table->string('uploader_email')->change();
            $table->string('uploader_role')->change();
        });

        Schema::table('task_archive_comments', function (Blueprint $table): void {
            $table->string('author_name')->change();
            $table->string('author_email')->change();
            $table->string('author_role')->change();
        });

        Schema::table('task_archive_assignments', function (Blueprint $table): void {
            $table->string('assignee_name')->change();
            $table->string('assignee_email')->change();
            $table->string('assignee_role')->change();
        });

        Schema::table('task_archive_history', function (Blueprint $table): void {
            $table->string('actor_name')->change();
            $table->string('actor_email')->change();
            $table->string('actor_role')->change();
        });

        Schema::table('task_archives', function (Blueprint $table): void {
            $table->string('creator_name')->change();
            $table->string('creator_email')->change();
            $table->string('creator_role')->change();
            $table->string('department_name')->change();
            $table->string('archiver_name')->change();
            $table->string('archiver_email')->change();
            $table->string('archiver_role')->change();
        });
    }
};
