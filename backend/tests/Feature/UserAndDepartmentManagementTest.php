<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserAndDepartmentManagementTest extends TestCase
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
            $table->foreign('task_id')->references('id')->on('tasks')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
        });

        Route::middleware(['auth:sanctum', 'role:admin'])
            ->get('/_test/role-protected', fn () => response()->json(['authorized' => true]));
    }

    public function test_user_can_log_in_and_receive_a_sanctum_token(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Employee', 'login@example.test');

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'fixture-password',
        ])
            ->assertOk()
            ->assertJsonPath('message', 'Login successful.')
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.role', 'employee')
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'email', 'role', 'department_id']]);

        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_login_rejects_invalid_credentials(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Employee', 'login@example.test');

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'incorrect-password',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_login_is_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/login', [
                'email' => 'missing@example.test',
                'password' => 'incorrect-password',
            ])->assertUnprocessable();
        }

        $this->postJson('/api/login', [
            'email' => 'missing@example.test',
            'password' => 'incorrect-password',
        ])->assertStatus(429);
    }

    public function test_logout_revokes_the_current_sanctum_token(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Employee', 'logout@example.test');
        $token = $user->createToken('test-device')->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/logout')
            ->assertOk()
            ->assertJsonPath('message', 'Logout successful.');

        $this->assertSame(0, $user->tokens()->count());
        app('auth')->forgetGuards();
        $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_logout_revokes_only_current_device_token(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Employee', 'logout-device@example.test');

        $tokenA = $user->createToken('device-a')->plainTextToken;
        $tokenB = $user->createToken('device-b')->plainTextToken;

        $this->assertSame(2, $user->tokens()->count());

        // Authenticate with token A and logout
        $this->withToken($tokenA)
            ->postJson('/api/logout')
            ->assertOk()
            ->assertJsonPath('message', 'Logout successful.');

        // Token A should be revoked
        app('auth')->forgetGuards();
        $this->withToken($tokenA)->getJson('/api/me')->assertUnauthorized();

        // Token B should still be valid
        $this->withToken($tokenB)->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('id', $user->id);
    }

    public function test_token_created_by_login_has_expiration(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Employee', 'expiration@example.test');

        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'fixture-password',
        ]);

        $response->assertOk()
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'email', 'role', 'department_id']]);

        $user->refresh();
        $token = $user->tokens()->latest()->first();
        $this->assertNotNull($token);
        $this->assertNotNull($token->created_at);
        // Token should have no explicit expires_at (relying on global expiration)
        $this->assertNull($token->expires_at);
    }

    public function test_expired_token_returns_401(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Employee', 'expired-token@example.test');

        // Create a token with created_at older than the 30-day expiration window
        $newAccessToken = $user->createToken('expired-device');
        $newAccessToken->accessToken->created_at = now()->subMinutes(43201); // 1 minute past 30 days
        $newAccessToken->accessToken->save();

        $this->withToken($newAccessToken->plainTextToken)
            ->getJson('/api/me')
            ->assertUnauthorized();
    }

    public function test_token_prefix_is_applied_to_generated_tokens(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Employee', 'prefix@example.test');

        $newAccessToken = $user->createToken('prefix-device');

        // The plain text token format is {id}|{prefix}{random}{crc}
        // The portion after the first | should start with the configured prefix
        $plainTextToken = $newAccessToken->plainTextToken;
        $parts = explode('|', $plainTextToken, 2);
        $this->assertSame(2, count($parts));
        $this->assertStringStartsWith('sanctum-', $parts[1]);
    }

    public function test_valid_token_works_within_30_day_window(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Employee', 'valid-token@example.test');

        // Create a token 29 days ago (within the 30-day window)
        $token = $user->createToken('recent-device');
        $token->accessToken->created_at = now()->subMinutes(43199);
        $token->accessToken->save();

        $this->withToken($token->plainTextToken)
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('id', $user->id);
    }

    public function test_token_with_explicit_expires_at_in_past_is_rejected(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Employee', 'explicit-expired@example.test');

        $token = $user->createToken('explicit-expired');
        $token->accessToken->expires_at = now()->subHour();
        $token->accessToken->save();

        $this->withToken($token->plainTextToken)
            ->getJson('/api/me')
            ->assertUnauthorized();
    }

    public function test_inactive_user_cannot_use_token(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Employee', 'inactive-token@example.test');
        $user->status = 'inactive';
        $user->save();

        $token = $user->createToken('inactive-device');

        $this->withToken($token->plainTextToken)
            ->getJson('/api/me')
            ->assertForbidden()
            ->assertJsonPath('message', 'Your account is inactive.');
    }

    public function test_authenticated_api_rate_limiting_returns_429(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Employee', 'rate-limit@example.test');
        $token = $user->createToken('rate-limit-device')->plainTextToken;

        // The auth.api limiter allows 120 requests per minute per user.
        // Send 120 requests that should pass, then the 121st should be 429.
        for ($i = 0; $i < 119; $i++) {
            $this->withToken($token)
                ->getJson('/api/me')
                ->assertOk();
        }

        // The 120th request should still pass
        $this->withToken($token)
            ->getJson('/api/me')
            ->assertOk();

        // The 121st request should be rate limited
        $this->withToken($token)
            ->getJson('/api/me')
            ->assertStatus(429);
    }

    public function test_authenticated_user_can_fetch_me_with_role_and_department(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Employee', 'me@example.test');
        Sanctum::actingAs($user->load(['role', 'department']));

        $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('id', $user->id)
            ->assertJsonPath('role.name', 'employee')
            ->assertJsonPath('department.name', 'Engineering')
            ->assertJsonMissingPath('data')
            ->assertJsonMissingPath('password')
            ->assertJsonMissingPath('remember_token');
    }

    public function test_admin_can_list_all_users_without_sensitive_fields(): void
    {
        $department = $this->createDepartment('Engineering');
        $this->createUser('admin', null, 'Admin User', 'admin@example.test');
        $employee = $this->createUser('employee', $department, 'Employee User', 'employee@example.test');
        $this->actingAsRole('admin');

        $this->getJson('/api/users')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonMissingPath('data.0.password')
            ->assertJsonMissingPath('data.0.remember_token');

        $this->getJson('/api/users/'.$employee->id)
            ->assertOk()
            ->assertJsonPath('data.email', 'employee@example.test')
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.remember_token');
    }

    public function test_admin_can_create_a_user_with_a_hashed_password(): void
    {
        $department = $this->createDepartment('Engineering');
        $role = $this->createRole('employee');
        $this->actingAsRole('admin');

        $this->postJson('/api/users', [
            'name' => 'New Employee',
            'email' => 'new.employee@example.test',
            'password' => 'correct-horse-battery',
            'role_id' => $role->id,
            'department_id' => $department->id,
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'New Employee')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.remember_token');

        $user = User::query()->where('email', 'new.employee@example.test')->firstOrFail();
        $this->assertTrue(Hash::check('correct-horse-battery', $user->password));
    }

    public function test_admin_cannot_create_a_manager_or_employee_without_a_department(): void
    {
        $role = $this->createRole('employee');
        $this->actingAsRole('admin');

        $this->postJson('/api/users', [
            'name' => 'Unassigned Employee',
            'email' => 'unassigned@example.test',
            'password' => 'correct-horse-battery',
            'role_id' => $role->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');
    }

    public function test_passwords_longer_than_128_characters_are_rejected_on_create_and_update(): void
    {
        $department = $this->createDepartment('Engineering');
        $role = $this->createRole('employee');
        $user = $this->createUser('employee', $department, 'Existing Employee', 'existing@example.test');
        $this->actingAsRole('admin');
        $longPassword = str_repeat('p', 129);

        $this->postJson('/api/users', [
            'name' => 'New Employee',
            'email' => 'new.employee@example.test',
            'password' => $longPassword,
            'role_id' => $role->id,
            'department_id' => $department->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->putJson('/api/users/'.$user->id, ['password' => $longPassword])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');
    }

    public function test_admin_can_update_a_user(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Old Name', 'old@example.test');
        $this->actingAsRole('admin');

        $this->putJson('/api/users/'.$user->id, [
            'name' => 'Updated Name',
            'email' => 'updated@example.test',
            'password' => 'new-secure-password',
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Updated Name')
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.remember_token');

        $user->refresh();
        $this->assertSame('updated@example.test', $user->email);
        $this->assertTrue(Hash::check('new-secure-password', $user->password));
    }

    public function test_admin_can_activate_and_deactivate_a_user(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $this->actingAsRole('admin');

        $this->patchJson('/api/users/'.$user->id.'/status', ['status' => 'inactive'])
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive');

        $this->patchJson('/api/users/'.$user->id.'/status', ['status' => 'active'])
            ->assertOk()
            ->assertJsonPath('data.status', 'active');
    }

    public function test_admin_cannot_deactivate_their_own_account(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'self-status-admin@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'status-employee@example.test');
        Sanctum::actingAs($admin->load('role'));

        $this->patchJson('/api/users/'.$admin->id.'/status', ['status' => 'inactive'])
            ->assertUnprocessable()
            ->assertJsonStructure(['message', 'errors' => ['status']])
            ->assertJsonValidationErrors('status');

        $this->assertDatabaseHas('users', [
            'id' => $admin->id,
            'status' => 'active',
        ]);

        $this->patchJson('/api/users/'.$employee->id.'/status', ['status' => 'inactive'])
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive');

        $this->assertDatabaseHas('users', [
            'id' => $employee->id,
            'status' => 'inactive',
        ]);
    }

    public function test_deactivating_a_user_revokes_all_of_their_tokens(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $user->createToken('phone');
        $user->createToken('tablet');
        $this->actingAsRole('admin');

        $this->patchJson('/api/users/'.$user->id.'/status', ['status' => 'inactive'])
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive');

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_put_user_deactivation_revokes_all_of_their_tokens(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'put-deactivate-admin@example.test');
        $user = $this->createUser('employee', $department, 'Employee', 'put-deactivate@example.test');
        $user->createToken('phone');
        $user->createToken('tablet');
        Sanctum::actingAs($admin->load('role'));

        $this->putJson('/api/users/'.$user->id, ['status' => 'inactive'])
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive');

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_activating_a_user_does_not_revoke_their_tokens(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        $user->status = 'inactive';
        $user->save();
        $user->createToken('phone');
        $this->actingAsRole('admin');

        $this->patchJson('/api/users/'.$user->id.'/status', ['status' => 'active'])
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_inactive_users_with_existing_tokens_cannot_access_protected_routes(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('admin', $department, 'Admin User', 'admin@example.test');
        $token = $user->createToken('existing-device')->plainTextToken;
        $user->status = 'inactive';
        $user->save();

        $this->withToken($token)
            ->getJson('/api/users')
            ->assertForbidden()
            ->assertJsonPath('message', 'Your account is inactive.');

        $this->withToken($token)
            ->getJson('/api/me')
            ->assertForbidden()
            ->assertJsonPath('message', 'Your account is inactive.');

        $this->withToken($token)
            ->getJson('/_test/role-protected')
            ->assertForbidden()
            ->assertJsonPath('message', 'Your account is inactive.');
    }

    public function test_admin_can_list_create_view_and_update_departments(): void
    {
        $this->createDepartment('Engineering');
        $this->actingAsRole('admin');

        $this->getJson('/api/departments')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $response = $this->postJson('/api/departments', [
            'name' => 'Operations',
            'description' => 'Company operations',
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Operations');

        $departmentId = $response->json('data.id');

        $this->getJson('/api/departments/'.$departmentId)
            ->assertOk()
            ->assertJsonPath('data.description', 'Company operations');

        $this->putJson('/api/departments/'.$departmentId, [
            'name' => 'Business Operations',
            'description' => null,
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Business Operations')
            ->assertJsonPath('data.description', null);
    }

    public function test_department_counts_report_real_employee_and_task_totals(): void
    {
        $engineering = $this->createDepartment('Engineering');
        $operations = $this->createDepartment('Operations');

        // Two employees belong to Engineering; its department manager and an
        // unassigned employee must not be counted as employees.
        $employeeOne = $this->createUser('employee', $engineering, 'Employee One', 'one@example.test');
        $this->createUser('employee', $engineering, 'Employee Two', 'two@example.test');
        $this->createUser('department_manager', $engineering, 'Manager', 'manager@example.test');
        $this->createUser('employee', null, 'Unassigned Employee', 'unassigned@example.test');

        $this->createTask($employeeOne, $engineering, 'First task');
        $this->createTask($employeeOne, $engineering, 'Second task');
        $trashedTask = $this->createTask($employeeOne, $engineering, 'Trashed task');
        $trashedTask->delete(); // soft-deleted tasks are excluded everywhere

        $this->actingAsRole('admin');

        // Index: both departments report the database totals in one query set.
        $this->getJson('/api/departments')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $engineering->id)
            ->assertJsonPath('data.0.employees_count', 2)
            ->assertJsonPath('data.0.tasks_count', 2)
            ->assertJsonPath('data.1.id', $operations->id)
            ->assertJsonPath('data.1.employees_count', 0)
            ->assertJsonPath('data.1.tasks_count', 0);

        // Detail endpoint reports the same counts.
        $this->getJson('/api/departments/'.$engineering->id)
            ->assertOk()
            ->assertJsonPath('data.employees_count', 2)
            ->assertJsonPath('data.tasks_count', 2);

        // Creating a department reports empty counts immediately.
        $this->postJson('/api/departments', ['name' => 'Quality Assurance'])
            ->assertCreated()
            ->assertJsonPath('data.employees_count', 0)
            ->assertJsonPath('data.tasks_count', 0);

        // Counts stay in sync after a user is moved to the department.
        $movedEmployee = $this->createUser('employee', null, 'Moved Employee', 'moved@example.test');
        $movedEmployee->department_id = $engineering->id;
        $movedEmployee->save();

        $this->getJson('/api/departments/'.$engineering->id)
            ->assertOk()
            ->assertJsonPath('data.employees_count', 3);
    }

    public function test_admin_cannot_delete_department_with_tasks(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');

        $task = $this->createTask($admin, $department, 'Task in department');
        Sanctum::actingAs($admin->load('role'));

        $response = $this->deleteJson('/api/departments/'.$department->id)
            ->assertStatus(409)
            ->assertJsonPath('message', 'This department cannot be deleted because it contains associated records.')
            ->assertJsonPath('errors.1', 'Cannot delete: 1 task(s) are assigned to this department.');

        // Department and all tasks are preserved
        $this->assertDatabaseHas('department', ['id' => $department->id]);
        $this->assertDatabaseHas('tasks', ['id' => $task->id]);
        $this->assertSame(1, Department::query()->count());
        $this->assertSame(1, Task::query()->count());
    }

    public function test_admin_cannot_delete_department_with_employees(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        Sanctum::actingAs($admin->load('role'));

        $response = $this->deleteJson('/api/departments/'.$department->id)
            ->assertStatus(409)
            ->assertJsonPath('message', 'This department cannot be deleted because it contains associated records.')
            ->assertJsonPath('errors.0', 'Cannot delete: 1 employee(s) are assigned to this department.');

        // Department and all employees are preserved
        $this->assertDatabaseHas('department', ['id' => $department->id]);
        $this->assertDatabaseHas('users', ['id' => $employee->id]);
    }

    public function test_admin_cannot_delete_department_with_tasks_and_employees(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');

        $task = $this->createTask($admin, $department, 'Task in department');
        Sanctum::actingAs($admin->load('role'));

        $response = $this->deleteJson('/api/departments/'.$department->id)
            ->assertStatus(409)
            ->assertJsonPath('message', 'This department cannot be deleted because it contains associated records.')
            ->assertJsonPath('errors.0', 'Cannot delete: 1 employee(s) are assigned to this department.')
            ->assertJsonPath('errors.1', 'Cannot delete: 1 task(s) are assigned to this department.');

        // All records preserved
        $this->assertDatabaseHas('department', ['id' => $department->id]);
        $this->assertDatabaseHas('users', ['id' => $employee->id]);
        $this->assertDatabaseHas('tasks', ['id' => $task->id]);
    }

    public function test_admin_can_delete_empty_department(): void
    {
        $department = $this->createDepartment('Engineering');
        $admin = $this->createUser('admin', null, 'Admin', 'admin@example.test');
        Sanctum::actingAs($admin->load('role'));

        $this->deleteJson('/api/departments/'.$department->id)
            ->assertOk()
            ->assertJsonPath('message', 'Department deleted successfully.');

        $this->assertDatabaseMissing('department', ['id' => $department->id]);
        $this->assertSame(0, Department::query()->count());
    }

    public function test_department_manager_cannot_delete_department(): void
    {
        $department = $this->createDepartment('Engineering');
        $manager = $this->createUser('department_manager', $department, 'Manager', 'manager@example.test');
        Sanctum::actingAs($manager->load('role'));

        $this->deleteJson('/api/departments/'.$department->id)->assertForbidden();
    }

    public function test_employee_cannot_delete_department(): void
    {
        $department = $this->createDepartment('Engineering');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        Sanctum::actingAs($employee->load('role'));

        $this->deleteJson('/api/departments/'.$department->id)->assertForbidden();
    }

    public function test_unauthenticated_cannot_delete_department(): void
    {
        $department = $this->createDepartment('Engineering');

        $this->deleteJson('/api/departments/'.$department->id)->assertUnauthorized();
    }

    private function createTask(User $creator, Department $department, string $title): Task
    {
        return Task::query()->create([
            'title' => $title,
            'description' => 'Task description.',
            'status' => 'pending',
            'priority' => 'medium',
            'created_by' => $creator->id,
            'department_id' => $department->id,
        ]);
    }

    public function test_admin_can_list_roles(): void
    {
        $this->createRole('admin');
        $this->createRole('employee');
        $this->createRole('department_manager');
        $this->actingAsRole('admin');

        $this->getJson('/api/roles')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonFragment([
                'name' => 'department_manager',
                'description' => null,
            ]);
    }

    public function test_department_manager_can_only_list_and_view_employees_in_their_department(): void
    {
        $ownDepartment = $this->createDepartment('Engineering');
        $otherDepartment = $this->createDepartment('Finance');
        $manager = $this->createUser('department_manager', $ownDepartment, 'Manager', 'manager@example.test');
        $ownEmployee = $this->createUser('employee', $ownDepartment, 'Own Employee', 'own@example.test');
        $secondManager = $this->createUser('department_manager', $ownDepartment, 'Second Manager', 'manager2@example.test');
        $otherEmployee = $this->createUser('employee', $otherDepartment, 'Other Employee', 'other@example.test');
        Sanctum::actingAs($manager->load('role'));

        $this->getJson('/api/users')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownEmployee->id);

        $this->getJson('/api/users/'.$ownEmployee->id)
            ->assertOk()
            ->assertJsonPath('data.id', $ownEmployee->id);

        $this->getJson('/api/users/'.$otherEmployee->id)->assertNotFound();
        $this->getJson('/api/users/'.$secondManager->id)->assertNotFound();
    }

    public function test_department_manager_cannot_manage_users_or_departments(): void
    {
        $department = $this->createDepartment('Engineering');
        $manager = $this->createUser('department_manager', $department, 'Manager', 'manager@example.test');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        Sanctum::actingAs($manager->load('role'));

        $this->postJson('/api/users', [])->assertForbidden();
        $this->putJson('/api/users/'.$employee->id, [])->assertForbidden();
        $this->patchJson('/api/users/'.$employee->id.'/status', ['status' => 'inactive'])->assertForbidden();
        $this->getJson('/api/departments')->assertForbidden();
        $this->postJson('/api/departments', [])->assertForbidden();
        $this->getJson('/api/departments/'.$department->id)->assertForbidden();
        $this->putJson('/api/departments/'.$department->id, [])->assertForbidden();
    }

    public function test_employee_cannot_access_user_or_department_management_endpoints(): void
    {
        $department = $this->createDepartment('Engineering');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        Sanctum::actingAs($employee->load('role'));

        $this->getJson('/api/users')->assertForbidden();
        $this->getJson('/api/departments')->assertForbidden();
        $this->postJson('/api/users', [])->assertForbidden();
    }

    public function test_department_manager_cannot_list_roles(): void
    {
        $department = $this->createDepartment('Engineering');
        $manager = $this->createUser('department_manager', $department, 'Manager', 'manager@example.test');
        Sanctum::actingAs($manager->load('role'));

        $this->getJson('/api/roles')->assertForbidden();
    }

    public function test_employee_cannot_list_roles(): void
    {
        $department = $this->createDepartment('Engineering');
        $employee = $this->createUser('employee', $department, 'Employee', 'employee@example.test');
        Sanctum::actingAs($employee->load('role'));

        $this->getJson('/api/roles')->assertForbidden();
    }

    public function test_management_endpoints_reject_unauthenticated_requests(): void
    {
        $this->getJson('/api/users')->assertUnauthorized();
        $this->getJson('/api/departments')->assertUnauthorized();
        $this->postJson('/api/users', [])->assertUnauthorized();
    }

    private function createRole(string $name): Role
    {
        return Role::query()->create(['name' => $name]);
    }

    private function createDepartment(string $name): Department
    {
        return Department::query()->create(['name' => $name]);
    }

    private function createUser(
        string $roleName,
        ?Department $department,
        string $name,
        string $email,
    ): User {
        $role = Role::query()->where('name', $roleName)->first()
            ?? $this->createRole($roleName);

        return User::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make('fixture-password'),
            'status' => 'active',
            'role_id' => $role->id,
            'department_id' => $department?->id,
        ]);
    }

    private function actingAsRole(string $roleName): User
    {
        $user = $this->createUser(
            $roleName,
            null,
            'Administrator',
            'actor-'.$roleName.'@example.test',
        );
        Sanctum::actingAs($user->load('role'));

        return $user;
    }
}
