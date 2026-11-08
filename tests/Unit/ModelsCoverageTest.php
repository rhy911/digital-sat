<?php

namespace Tests\Unit;

use App\Models\AnswerChoice;
use App\Models\Passage;
use App\Models\QuestionExplanation;
use App\Models\QuestionMedia;
use App\Models\ScoreConversion;
use App\Models\SprCorrectAnswer;
use App\Models\UserTestModuleSubmission;
use App\Models\UserTestScoreRevision;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ModelsCoverageTest extends TestCase
{
    public function test_passage_model_attributes_and_relations(): void
    {
        $passage = new Passage([
            'source_title' => 'Ancient History',
            'content' => 'Passage body text',
        ]);

        $this->assertSame('Ancient History', $passage->title);
        $this->assertSame('Passage body text', $passage->body);
        $this->assertInstanceOf(HasMany::class, $passage->questions());
    }

    public function test_answer_choice_model_relations(): void
    {
        $choice = new AnswerChoice([
            'label' => 'A',
            'content' => 'Choice content',
            'is_correct' => true,
        ]);

        $this->assertTrue($choice->is_correct);
        $this->assertInstanceOf(BelongsTo::class, $choice->question());
    }

    public function test_spr_correct_answer_model_relations(): void
    {
        $spr = new SprCorrectAnswer([
            'answer' => '42',
            'answer_type' => 'exact',
        ]);

        $this->assertSame('42', $spr->answer);
        $this->assertInstanceOf(BelongsTo::class, $spr->question());
    }

    public function test_question_explanation_model_relations(): void
    {
        $exp = new QuestionExplanation([
            'explanation' => 'Main explanation',
        ]);

        $this->assertSame('Main explanation', $exp->explanation);
        $this->assertInstanceOf(BelongsTo::class, $exp->question());
    }

    public function test_question_media_model_relations(): void
    {
        $media = new QuestionMedia([
            'file_path' => 'media/img.png',
            'media_type' => 'image',
        ]);

        $this->assertSame('media/img.png', $media->file_path);
        $this->assertInstanceOf(BelongsTo::class, $media->question());
    }

    public function test_score_conversion_model_relations(): void
    {
        $conversion = new ScoreConversion([
            'raw_score' => 15,
            'scaled_score' => 450,
        ]);

        $this->assertSame(15, $conversion->raw_score);
        $this->assertInstanceOf(BelongsTo::class, $conversion->test());
        $this->assertInstanceOf(BelongsTo::class, $conversion->conversionSet());
    }

    public function test_user_test_module_submission_model_relations_and_casts(): void
    {
        $sub = new UserTestModuleSubmission([
            'result' => ['score' => 10],
            'submitted_at' => '2026-11-08 02:00:00',
        ]);

        $this->assertSame(['score' => 10], $sub->result);
        $this->assertInstanceOf(Carbon::class, $sub->submitted_at);
        $this->assertInstanceOf(BelongsTo::class, $sub->userTest());
        $this->assertInstanceOf(BelongsTo::class, $sub->module());
        $this->assertInstanceOf(BelongsTo::class, $sub->issuedNextModule());
    }

    public function test_user_test_score_revision_model_relations_and_casts(): void
    {
        $rev = new UserTestScoreRevision([
            'reason' => 'Formula update',
            'previous_score' => ['total' => 1200],
            'revised_score' => ['total' => 1250],
            'created_at' => '2026-11-08 02:00:00',
        ]);

        $this->assertSame(['total' => 1200], $rev->previous_score);
        $this->assertSame(['total' => 1250], $rev->revised_score);
        $this->assertInstanceOf(Carbon::class, $rev->created_at);
        $this->assertInstanceOf(BelongsTo::class, $rev->userTest());
    }
}
