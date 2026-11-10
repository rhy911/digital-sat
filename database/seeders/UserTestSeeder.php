<?php

namespace Database\Seeders;

use App\Models\Assignment;
use App\Models\AssignmentRecipient;
use App\Models\Classroom;
use App\Models\ClassroomMembership;
use App\Models\Test;
use App\Models\User;
use App\Models\UserTest;
use App\Models\UserTestMergeAlias;
use Illuminate\Database\Seeder;

class UserTestSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $user = User::first();
        $test = Test::first();

        if ($user && $test) {
            UserTest::create([
                'user_id' => $user->id,
                'test_id' => $test->id,
                'score_reading_writing' => 700,
                'score_math' => 750,
                'total_score' => 1450,
                'status' => 'completed',
                'completed_at' => now()->subDays(5),
            ]);

            UserTest::create([
                'user_id' => $user->id,
                'test_id' => $test->id,
                'score_reading_writing' => 680,
                'score_math' => 720,
                'total_score' => 1400,
                'status' => 'completed',
                'completed_at' => now()->subDays(12),
            ]);
        }

        $student = User::where('email', 'student1@gmail.com')->first();
        if ($student && $test) {
            $dest = UserTest::create([
                'user_id' => $student->id,
                'test_id' => $test->id,
                'score_reading_writing' => 700,
                'score_math' => 720,
                'total_score' => 1420,
                'status' => 'completed',
                'completed_at' => now()->subDays(3),
            ]);

            UserTestMergeAlias::updateOrCreate(
                ['source_ulid' => '01AN4Z07BY79KA1307SR9X4M88'],
                [
                    'source_user_test_id' => 999999,
                    'user_id' => $student->id,
                    'destination_user_test_id' => $dest->id,
                    'terminal_module_id' => 1,
                    'receipts' => [
                        1 => [
                            'status' => 'success',
                            'test_completed' => true,
                            'redirect_url' => '/home',
                            'results_url' => route('student.scores.show', $dest, false),
                        ],
                    ],
                ]
            );

            $teacher = User::where('email', 'teacher@gmail.com')->first();
            $practiceTest = Test::where('title', 'Digital SAT Practice 1')->first() ?? $test;

            if ($teacher) {
                $classroom = Classroom::firstOrCreate(
                    ['name' => 'SAT Prep Mastery Class'],
                    [
                        'owner_id' => $teacher->id,
                        'status' => 'active',
                        'description' => 'Targeted SAT preparation classroom',
                    ]
                );

                ClassroomMembership::firstOrCreate(
                    ['classroom_id' => $classroom->id, 'student_id' => $student->id],
                    ['status' => 'active', 'decided_at' => now()]
                );

                $assignment = Assignment::firstOrCreate(
                    ['title' => 'Math Section Homework', 'classroom_id' => $classroom->id],
                    [
                        'teacher_id' => $teacher->id,
                        'test_id' => $practiceTest->id,
                        'assign_type' => 'section',
                        'section_type' => 'math',
                        'attempt_limit' => 2,
                        'status' => 'published',
                        'published_at' => now()->subDays(2),
                    ]
                );

                AssignmentRecipient::firstOrCreate(
                    ['assignment_id' => $assignment->id, 'student_id' => $student->id],
                    ['status' => 'active', 'assigned_at' => now()->subDays(2)]
                );

                UserTest::where('assignment_id', $assignment->id)
                    ->where('user_id', $student->id)
                    ->forceDelete();
            }
        }
    }
}
