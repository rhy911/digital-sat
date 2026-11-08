<?php

namespace Tests\Unit;

use App\Data\PreviewQuestions;
use Tests\TestCase;

class PreviewQuestionsTest extends TestCase
{
    public function test_reading_writing_preview_questions_have_valid_structure(): void
    {
        $questions = PreviewQuestions::readingWriting();

        $this->assertCount(6, $questions);

        foreach ($questions as $question) {
            $this->assertNotEmpty($question->id);
            $this->assertNotEmpty($question->stem);
            $this->assertSame('reading_writing', $question->section_type);
            $this->assertSame('multiple_choice', $question->question_type);
            $this->assertContains($question->difficulty, ['easy', 'medium', 'hard']);
            $this->assertNotEmpty($question->answerChoices);
            $correctChoices = $question->answerChoices->where('is_correct', true);
            $this->assertCount(1, $correctChoices);
        }
    }

    public function test_math_preview_questions_have_valid_structure(): void
    {
        $questions = PreviewQuestions::math();

        $this->assertCount(6, $questions);

        foreach ($questions as $question) {
            $this->assertNotEmpty($question->id);
            $this->assertNotEmpty($question->stem);
            $this->assertSame('math', $question->section_type);
            $this->assertContains($question->difficulty, ['easy', 'medium', 'hard']);
            if ($question->question_type === 'multiple_choice') {
                $this->assertNotEmpty($question->answerChoices);
                $correctChoices = $question->answerChoices->where('is_correct', true);
                $this->assertCount(1, $correctChoices);
            } else {
                $this->assertSame('student_produced_response', $question->question_type);
                $this->assertNotEmpty($question->sprCorrectAnswers);
            }
        }
    }
}
