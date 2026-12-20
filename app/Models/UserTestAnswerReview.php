<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserTestAnswerReview extends Model
{
    public const ERROR_LABELS = [
        'conceptual_gap' => 'Conceptual / knowledge gap',
        'misread_question' => 'Misread question',
        'misread_text_or_data' => 'Misread passage, text, or data',
        'wrong_strategy' => 'Wrong strategy',
        'calculation' => 'Calculation error',
        'grammar_rule' => 'Grammar rule error',
        'elimination' => 'Elimination error',
        'careless' => 'Careless error',
        'time_pressure' => 'Time pressure',
        'guess' => 'Guess',
        'omitted' => 'Omitted',
    ];

    protected $fillable = [
        'user_test_answer_id',
        'student_error_type',
        'student_note',
        'teacher_error_type',
        'teacher_id',
    ];

    /** @return BelongsTo<UserTestAnswer, $this> */
    public function answer(): BelongsTo
    {
        return $this->belongsTo(UserTestAnswer::class, 'user_test_answer_id');
    }

    /** @return BelongsTo<User, $this> */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function effectiveErrorType(?UserTestAnswer $answer = null): string
    {
        return $this->teacher_error_type
            ?? $this->student_error_type
            ?? ($answer && ($answer->selected_answer === null || $answer->selected_answer === '') ? 'omitted' : 'unclassified');
    }
}
