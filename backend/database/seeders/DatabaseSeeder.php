<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $roles = collect(['admin', 'department_manager', 'employee'])
            ->mapWithKeys(fn (string $name) => [$name => Role::query()->firstOrCreate(['name' => $name])]);
        $department = Department::query()->firstOrCreate(['name' => 'General']);

        User::query()->firstOrCreate(['email' => 'test@example.com'], [
            'name' => 'Test User',
            'role_id' => $roles['admin']->id,
            'department_id' => $department->id,
            'password' => 'password',
        ]);
    }
}
