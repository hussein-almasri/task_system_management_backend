<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PasswordResetTest extends TestCase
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
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });

        $schema->create('password_reset_tokens', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        // Seed roles
        Role::query()->create(['name' => 'admin', 'description' => 'Administrator']);
        Role::query()->create(['name' => 'department_manager', 'description' => 'Department manager']);
        Role::query()->create(['name' => 'employee', 'description' => 'Employee']);
    }

    public function test_password_reset_request_with_valid_email_returns_generic_success(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Test User', 'user@example.test');
        $user->password = Hash::make('password123');
        $user->save();

        $response = $this->postJson('/api/password/email', [
            'email' => 'user@example.test',
        ]);

        $response->assertOk()
            ->assertJson([
                'message' => 'If an account exists for this email, a password reset link has been sent.',
            ]);

        // Verify a token was created
        $this->assertNotNull(
            DB::table('password_reset_tokens')->where('email', 'user@example.test')->value('token')
        );
    }

    public function test_password_reset_request_with_invalid_email_returns_422(): void
    {
        $response = $this->postJson('/api/password/email', [
            'email' => 'not-an-email',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_password_reset_request_with_unregistered_email_does_not_reveal_existence(): void
    {
        // Email that does not exist in the database
        $response = $this->postJson('/api/password/email', [
            'email' => 'nonexistent@example.test',
        ]);

        // Same generic success response regardless of email existence
        $response->assertOk()
            ->assertJson([
                'message' => 'If an account exists for this email, a password reset link has been sent.',
            ]);

        // No token should be created for non-existent email
        $this->assertNull(
            DB::table('password_reset_tokens')->where('email', 'nonexistent@example.test')->value('token')
        );
    }

    public function test_password_reset_request_returns_generic_message_for_missing_email(): void
    {
        $response = $this->postJson('/api/password/email', [
            'email' => '',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_successful_password_reset_with_valid_token(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Test User', 'user@example.test');
        $user->password = Hash::make('oldpassword');
        $user->save();

        // Create a reset token manually with plain text token (hashed with bcrypt in DB)
        $plainToken = Str::random(60);
        DB::table('password_reset_tokens')->insert([
            'email' => 'user@example.test',
            'token' => Hash::make($plainToken),
            'created_at' => Carbon::now(),
        ]);

        // Reset the password with the plain text token
        $response = $this->postJson('/api/password/reset', [
            'email' => 'user@example.test',
            'token' => $plainToken,
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ]);

        $response->assertOk()
            ->assertJson([
                'message' => 'Your password has been reset successfully. Please sign in with your new password.',
            ]);

        // Verify the old password no longer works
        $this->assertFalse(Hash::check('oldpassword', User::find($user->id)->password));
        // Verify the new password works
        $this->assertTrue(Hash::check('newpassword123', User::find($user->id)->password));

        // Verify the reset token was deleted
        $this->assertNull(
            DB::table('password_reset_tokens')->where('email', 'user@example.test')->value('token')
        );
    }

    public function test_password_reset_with_invalid_token_returns_422(): void
    {
        $response = $this->postJson('/api/password/reset', [
            'email' => 'user@example.test',
            'token' => 'invalid-token-12345',
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ]);

        $response->assertUnprocessable()
            ->assertJson([
                'message' => 'The password reset token is invalid or has expired.',
            ]);
    }

    public function test_password_reset_with_expired_token_returns_422(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Test User', 'user@example.test');
        $user->password = Hash::make('oldpassword');
        $user->save();

        // Insert an expired token directly
        DB::table('password_reset_tokens')->insert([
            'email' => 'user@example.test',
            'token' => 'expired-token',
            'created_at' => Carbon::now()->subHours(2),
        ]);

        $response = $this->postJson('/api/password/reset', [
            'email' => 'user@example.test',
            'token' => 'expired-token',
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ]);

        $response->assertUnprocessable()
            ->assertJson([
                'message' => 'The password reset token is invalid or has expired.',
            ]);
    }

    public function test_password_reset_with_mismatched_password_confirmation_returns_422(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Test User', 'user@example.test');
        $user->password = Hash::make('oldpassword');
        $user->save();

        // Request a reset link to generate a token
        $this->postJson('/api/password/email', [
            'email' => 'user@example.test',
        ]);

        $token = DB::table('password_reset_tokens')->where('email', 'user@example.test')->value('token');

        $response = $this->postJson('/api/password/reset', [
            'email' => 'user@example.test',
            'token' => $token,
            'password' => 'newpassword123',
            'password_confirmation' => 'differentpassword',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('password');
    }

    public function test_password_reset_with_missing_fields_returns_422(): void
    {
        $response = $this->postJson('/api/password/reset', []);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['token', 'email', 'password']);
    }

    public function test_password_reset_invalidates_all_existing_sanctum_tokens(): void
    {
        $department = $this->createDepartment('Engineering');
        $user = $this->createUser('employee', $department, 'Test User', 'user@example.test');
        $user->password = Hash::make('oldpassword');
        $user->save();

        // Create an existing Sanctum token
        Sanctum::actingAs($user);
        $token = $user->createToken('flutter-app')->plainTextToken;

        $this->assertNotNull($token);

        // Create a reset token manually
        $plainToken = Str::random(60);
        DB::table('password_reset_tokens')->insert([
            'email' => 'user@example.test',
            'token' => Hash::make($plainToken),
            'created_at' => Carbon::now(),
        ]);

        // Reset password with the plain text token
        $this->postJson('/api/password/reset', [
            'email' => 'user@example.test',
            'token' => $plainToken,
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ]);

        // Verify all tokens were deleted
        $this->assertCount(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->get());
    }

    public function test_password_reset_rate_limiting_on_email_request(): void
    {
        RateLimiter::for('password.email', function () {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(2);
        });

        // First two requests should succeed
        $this->postJson('/api/password/email', ['email' => 'a@example.test']);
        $this->postJson('/api/password/email', ['email' => 'b@example.test']);

        // Third request should be rate limited
        $response = $this->postJson('/api/password/email', ['email' => 'c@example.test']);
        $response->assertStatus(429);
    }

    private function createDepartment(string $name): Department
    {
        return Department::query()->create(['name' => $name]);
    }

    private function createUser(string $roleName, ?Department $department, string $name, string $email): User
    {
        $role = Role::query()->where('name', $roleName)->first();

        return User::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make('fixture-password'),
            'status' => 'active',
            'role_id' => $role->id,
            'department_id' => $department?->id,
        ]);
    }
}
