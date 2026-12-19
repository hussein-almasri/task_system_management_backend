<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table): void {
            $table->integer('id', true)->primary();
            $table->string('name')->unique();
            $table->string('description')->nullable();
            $table->timestamp('created_at')->nullable()->useCurrent();
            $table->timestamp('updated_at')->nullable()->useCurrent()->useCurrentOnUpdate();
        });

        Schema::create('department', function (Blueprint $table): void {
            $table->integer('id', true)->primary();
            $table->string('name')->unique();
            $table->string('description')->nullable();
            $table->timestamp('created_at')->nullable()->useCurrent();
            $table->timestamp('updated_at')->nullable()->useCurrent()->useCurrentOnUpdate();
        });

        Schema::create('users', function (Blueprint $table): void {
            $table->integer('id', true)->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('status', 20)->default('active');
            $table->integer('role_id');
            $table->integer('department_id')->nullable();
            $table->timestamp('created_at')->nullable()->useCurrent();
            $table->timestamp('updated_at')->nullable()->useCurrent()->useCurrentOnUpdate();
            $table->index('role_id');
            $table->index('department_id');
            $table->foreign('role_id')->references('id')->on('roles')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('department_id')->references('id')->on('department')->restrictOnDelete()->restrictOnUpdate();
        });

        Schema::create('tasks', function (Blueprint $table): void {
            $table->integer('id', true)->primary();
            $table->string('title');
            $table->text('description');
            $table->string('status', 20)->default('pending');
            $table->string('priority', 20)->default('medium');
            $table->dateTime('due_date')->nullable();
            $table->integer('created_by');
            $table->integer('department_id');
            $table->timestamp('created_at')->nullable()->useCurrent();
            $table->timestamp('updated_at')->nullable()->useCurrent()->useCurrentOnUpdate();
            $table->index('created_by');
            $table->index('department_id');
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('department_id')->references('id')->on('department')->restrictOnDelete()->restrictOnUpdate();
        });

        Schema::create('task_assignments', function (Blueprint $table): void {
            $table->integer('id', true)->primary();
            $table->integer('task_id');
            $table->integer('user_id');
            $table->boolean('is_responsible')->default(false);
            $table->timestamp('assigned_at')->nullable()->useCurrent();
            $table->unique(['task_id', 'user_id']);
            $table->index('user_id');
            $table->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
        });

        Schema::create('task_history', function (Blueprint $table): void {
            $table->integer('id', true)->primary();
            $table->integer('task_id');
            $table->integer('user_id');
            $table->string('action', 100);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->timestamp('created_at')->nullable()->useCurrent();
            $table->index('task_id');
            $table->index('user_id');
            $table->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
        });

        Schema::create('notifications', function (Blueprint $table): void {
            $table->integer('id', true)->primary();
            $table->integer('user_id');
            $table->integer('task_id');
            $table->string('type', 50);
            $table->string('title');
            $table->text('message');
            $table->boolean('is_read')->default(false);
            $table->timestamp('created_at')->nullable()->useCurrent();
            $table->index('user_id');
            $table->index('task_id');
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete()->restrictOnUpdate();
        });

        Schema::create('task_comments', function (Blueprint $table): void {
            $table->integer('id', true)->primary();
            $table->integer('task_id');
            $table->integer('user_id');
            $table->text('comment');
            $table->timestamp('created_at')->nullable()->useCurrent();
            $table->timestamp('updated_at')->nullable()->useCurrent()->useCurrentOnUpdate();
            $table->softDeletes();
            $table->index('task_id');
            $table->index('user_id');
            $table->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
        });

        Schema::create('task_attachments', function (Blueprint $table): void {
            $table->integer('id', true)->primary();
            $table->integer('task_id');
            $table->integer('user_id');
            $table->string('file_path', 500);
            $table->string('file_name');
            $table->string('file_type', 100)->nullable();
            $table->unsignedBigInteger('file_size')->nullable()->default(null);
            $table->timestamp('created_at')->nullable()->useCurrent();
            $table->index('task_id');
            $table->index('user_id');
            $table->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
        });

        if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            \Illuminate\Support\Facades\DB::statement("ALTER TABLE tasks ADD CONSTRAINT tasks_status_check CHECK (status IN ('pending', 'in_progress', 'on_hold', 'completed', 'cancelled'))");
            \Illuminate\Support\Facades\DB::statement("ALTER TABLE tasks ADD CONSTRAINT tasks_priority_check CHECK (priority IN ('low', 'medium', 'high', 'urgent'))");
            \Illuminate\Support\Facades\DB::statement("ALTER TABLE roles ADD CONSTRAINT roles_name_check CHECK (name IN ('admin', 'department_manager', 'employee'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('task_attachments');
        Schema::dropIfExists('task_comments');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('task_history');
        Schema::dropIfExists('task_assignments');
        Schema::dropIfExists('tasks');
        Schema::dropIfExists('users');
        Schema::dropIfExists('department');
        Schema::dropIfExists('roles');
    }
};
