<?php

namespace App\Services;

use App\Models\Module;
use App\Models\Question;
use App\Models\ScoreConversionSet;
use App\Models\Section;
use App\Models\Test;
use Illuminate\Validation\ValidationException;

class FormScoringAuditService
{
    public function __construct(private TestStructureService $structures) {}

    /**
     * @return array{eligible:bool,errors:array<int,string>,warnings:array<int,string>,form_checksum:string}
     */
    public function audit(Test $test, ?ScoreConversionSet $set = null): array
    {
        $errors = [];
        $warnings = [];
        $test->load('sections.modules.questions');

        if ($test->test_type !== Test::TYPE_FULL) {
            $errors[] = 'Only Normal Full tests accept raw score conversion tables.';
        }

        try {
            $this->structures->validate($test);
        } catch (ValidationException $exception) {
            $errors[] = collect($exception->errors())->flatten()->first() ?? 'Test structure is invalid.';
        }

        foreach ($test->sections as $section) {
            $expectedCount = $section->type === Section::TYPE_RW ? Module::RW_QUESTIONS : Module::MATH_QUESTIONS;
            $expectedDuration = $section->type === Section::TYPE_RW ? Module::RW_DURATION : Module::MATH_DURATION;
            $seen = [];

            foreach ($section->modules as $module) {
                if ($module->questions->count() !== $expectedCount || (int) $module->total_questions !== $expectedCount) {
                    $errors[] = "{$section->name}, {$this->moduleLabel($module)} requires exactly {$expectedCount} questions.";
                }
                if ((int) $module->duration_minutes !== $expectedDuration) {
                    $errors[] = "{$section->name}, {$this->moduleLabel($module)} requires {$expectedDuration} minutes.";
                }
                foreach ($module->questions as $question) {
                    if (isset($seen[$question->id])) {
                        $errors[] = "{$section->name} repeats question {$question->id} across modules.";
                    }
                    $seen[$question->id] = true;
                }
            }
        }

        if ($set) {
            $errors = array_merge($errors, $this->conversionErrors($test, $set));
        } else {
            $warnings[] = 'No conversion set supplied; conversion coverage was not checked.';
        }

        return [
            'eligible' => $errors === [],
            'errors' => array_values(array_unique($errors)),
            'warnings' => $warnings,
            'form_checksum' => $this->formChecksum($test),
        ];
    }

    public function formChecksum(Test $test): string
    {
        $test->loadMissing('sections.modules.questions');
        $payload = $test->sections->sortBy('order')->map(function (Section $section): array {
            return [
                'type' => $section->type,
                'order' => (int) $section->order,
                'modules' => $section->modules->sortBy([['module_number', 'asc'], ['difficulty_level', 'asc']])->map(function (Module $module): array {
                    return [
                        'number' => (int) $module->module_number,
                        'difficulty' => $module->difficulty_level,
                        'duration' => (int) $module->duration_minutes,
                        'questions' => $module->questions->sortBy('pivot.position')->map(function (Question $question): array {
                            return [
                                'id' => (int) $question->id,
                                'pretest' => (bool) $question->is_pretest,
                                'a' => (float) $question->irt_a,
                                'b' => (float) $question->irt_b,
                                'c' => (float) $question->irt_c,
                            ];
                        })->values()->all(),
                    ];
                })->values()->all(),
            ];
        })->values()->all();

        return hash('sha256', json_encode($payload, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    }

    public function scoringFingerprint(Test $test): string
    {
        $test->loadMissing([
            'sections.modules.questions.answerChoices',
            'sections.modules.questions.sprCorrectAnswers',
            'sections.modules.questions.passage',
        ]);

        $payload = [
            'test_type' => $test->test_type,
            'break_duration_minutes' => (int) $test->break_duration_minutes,
            'sections' => $test->sections->sortBy('order')->values()->map(function (Section $section): array {
                return [
                    'type' => $section->type,
                    'order' => (int) $section->order,
                    'modules' => $section->modules->sortBy([['module_number', 'asc'], ['difficulty_level', 'asc'], ['order', 'asc']])->values()->map(function (Module $module): array {
                        return [
                            'number' => (int) $module->module_number,
                            'difficulty' => $module->difficulty_level,
                            'duration' => (int) $module->duration_minutes,
                            'total_questions' => (int) $module->total_questions,
                            'questions' => $module->questions->sortBy('pivot.position')->values()->map(function (Question $question): array {
                                $choices = $question->answerChoices
                                    ->sortBy('label')
                                    ->values()
                                    ->map(fn ($c) => [
                                        'label' => (string) $c->label,
                                        'content' => trim((string) $c->content),
                                        'is_correct' => (bool) $c->is_correct,
                                    ])->all();

                                $sprAnswers = $question->sprCorrectAnswers
                                    ->pluck('answer')
                                    ->map(fn ($a) => trim((string) $a))
                                    ->filter(fn ($a) => $a !== '')
                                    ->sort()
                                    ->values()
                                    ->all();

                                return [
                                    'position' => (int) ($question->pivot->position ?? 0),
                                    'section_type' => (string) $question->section_type,
                                    'question_type' => (string) $question->question_type,
                                    'difficulty' => (string) $question->difficulty,
                                    'is_pretest' => (bool) $question->is_pretest,
                                    'calculator_allowed' => (bool) $question->calculator_allowed,
                                    'stem' => trim((string) $question->stem),
                                    'passage' => $question->passage ? trim((string) $question->passage->content) : null,
                                    'choices' => $choices,
                                    'spr_correct_answers' => $sprAnswers,
                                    'spr_hint' => $question->spr_hint ? trim((string) $question->spr_hint) : null,
                                    'irt_a' => (float) $question->irt_a,
                                    'irt_b' => (float) $question->irt_b,
                                    'irt_c' => (float) $question->irt_c,
                                    'irt_calibration_status' => (string) $question->irt_calibration_status,
                                    'irt_calibration_version' => (string) $question->irt_calibration_version,
                                ];
                            })->all(),
                        ];
                    })->all(),
                ];
            })->all(),
        ];

        return hash('sha256', json_encode($payload, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<int, string>
     */
    private function conversionErrors(Test $test, ScoreConversionSet $set): array
    {
        $errors = [];
        $set->loadMissing('rows');
        if ((int) $set->test_id !== (int) $test->id) {
            return ['Conversion set does not belong to this test.'];
        }

        foreach ($test->sections as $section) {
            $m1 = $section->modules->first(fn ($module) => (int) $module->module_number === 1);
            $m2 = $section->modules->first(fn ($module) => (int) $module->module_number === 2);
            if ($m1 && $m2) {
                $scoredTotal = $m1->questions->where('is_pretest', false)->count()
                    + $m2->questions->where('is_pretest', false)->count();
                $rows = $set->rows
                    ->where('section_type', $section->type)
                    ->where('m2_difficulty', 'standard')
                    ->sortBy('raw_score')
                    ->values();
                if ($rows->pluck('raw_score')->map(fn ($score) => (int) $score)->all() !== range(0, $scoredTotal)) {
                    $errors[] = "{$section->name} conversion must cover raw scores 0 through {$scoredTotal}.";

                    continue;
                }
                $previous = null;
                foreach ($rows as $row) {
                    $scaled = (int) $row->scaled_score;
                    if ($scaled < 200 || $scaled > 800 || $scaled % 10 !== 0 || ($previous !== null && $scaled < $previous)) {
                        $errors[] = "{$section->name} conversion must be monotonic, 200-800, in 10-point increments.";
                        break;
                    }
                    $previous = $scaled;
                }
                if ($rows->isNotEmpty() && ((int) $rows->first()->scaled_score !== 200 || (int) $rows->last()->scaled_score !== 800)) {
                    $errors[] = "{$section->name} conversion must map zero correct to 200 and a perfect score to 800.";
                }
            }
        }

        return $errors;
    }

    private function moduleLabel(Module $module): string
    {
        return 'Module '.(int) $module->module_number.' '.ucfirst($module->difficulty_level);
    }
}
