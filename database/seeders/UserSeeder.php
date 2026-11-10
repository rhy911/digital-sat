<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        \App\Models\User::updateOrCreate(
            ['email' => 'admin@gmail.com'],
            [
                'name' => 'Admin User',
                'username' => 'admin',
                'password' => \Illuminate\Support\Facades\Hash::make('password'),
                'role' => 'admin',
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );

        \App\Models\User::updateOrCreate(
            ['email' => 'teacher@gmail.com'],
            [
                'name' => 'Teacher User',
                'username' => 'teacher',
                'password' => \Illuminate\Support\Facades\Hash::make('password'),
                'role' => 'teacher',
                'teacher_approval_status' => 'approved',
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );

        \App\Models\User::updateOrCreate(
            ['email' => 'teacher_pending@gmail.com'],
            [
                'name' => 'Pending Teacher User',
                'username' => 'teacher_pending',
                'password' => \Illuminate\Support\Facades\Hash::make('password'),
                'role' => 'teacher',
                'teacher_approval_status' => 'pending',
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );

        \App\Models\User::updateOrCreate(
            ['email' => 'student1@gmail.com'],
            [
                'name' => 'Student User',
                'username' => 'student1',
                'password' => \Illuminate\Support\Facades\Hash::make('password'),
                'role' => 'student',
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );

        \App\Models\User::updateOrCreate(
            ['email' => 'student2@gmail.com'],
            [
                'name' => 'Student Two',
                'username' => 'student2',
                'password' => \Illuminate\Support\Facades\Hash::make('password'),
                'role' => 'student',
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );

        \App\Models\User::factory(10)->create();
    }
}
