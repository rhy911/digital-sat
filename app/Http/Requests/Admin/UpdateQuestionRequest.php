<?php

namespace App\Http\Requests\Admin;

use App\Support\SatTaxonomy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateQuestionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $question = \App\Models\Question::findOrFail($this->route('id'));
        return $this->user()?->can('update', $question) ?? false;
    }

    protected function prepareForValidation()
    {
        if ($this->has('spr_answers')) {
            $val = $this->input('spr_answers');
            if (is_array($val)) {
                $filtered = array_values(array_filter($val, fn ($v) => $v !== null && trim((string) $v) !== ''));
                $this->merge(['spr_answers' => implode(', ', $filtered)]);
            } elseif ($val === null) {
                $this->merge(['spr_answers' => '']);
            }
        } else {
            if ($this->input('question_type') === \App\Models\Question::TYPE_SPR) {
                $this->merge(['spr_answers' => '']);
            }
        }

        if (is_string($this->input('correct_choice'))) {
            $this->merge(['correct_choice' => strtoupper(trim($this->input('correct_choice')))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'stem' => 'required|string',
            'question_type' => 'required|in:multiple_choice,student_produced_response',
            'difficulty' => 'nullable|in:easy,medium,hard',
            // Constrained to config/sat_taxonomy.php: both columns are used as
            // grouping keys by the score report and the analytics summaries, so
            // an invented value silently becomes its own one-question "skill".
            'skill_domain' => ['nullable', 'string', Rule::in(SatTaxonomy::domains())],
            'skill_subdomain' => ['nullable', 'string'],
            'spr_hint' => 'nullable|string',
            'is_pretest' => 'boolean',
            'calculator_allowed' => 'boolean',
            'passage_content' => 'nullable|string',
            'expected_time' => 'nullable|integer|min:0',
            
            // Choices & SPR & Explanation
            'correct_choice' => ['required_if:question_type,multiple_choice', 'string', 'max:1', Rule::in(['A', 'B', 'C', 'D'])],
            'choices' => 'required_if:question_type,multiple_choice|array',
            'choices.*.label' => ['required_with:choices', 'string', Rule::in(['A', 'B', 'C', 'D'])],
            'choices.*.content' => ['required_with:choices', 'string'],
            'spr_answers' => 'nullable|string',
            'explanation' => 'nullable|string',
            'rationale_a' => 'nullable|string',
            'rationale_b' => 'nullable|string',
            'rationale_c' => 'nullable|string',
            'rationale_d' => 'nullable|string',
            'strategy_tip' => 'nullable|string',
            'common_mistakes' => 'nullable|string',
        ];
    }

    /**
     * Custom validation rules checking for SPR answer necessity after basic validation.
     */
    public function withValidator(\Illuminate\Validation\Validator $validator): void
    {
        $validator->after(function ($validator) {
            $question = \App\Models\Question::findOrFail($this->route('id'));
            $questionType = $this->input('question_type');

            if ($questionType === \App\Models\Question::TYPE_SPR) {
                if ($question->section_type !== \App\Models\Section::TYPE_MATH) {
                    $validator->errors()->add('question_type', 'Student Produced Response questions are only allowed in Math.');
                }

                $sprAnswers = preg_split('/[,;|]/', (string) $this->input('spr_answers', ''));
                if (! array_filter(array_map('trim', $sprAnswers ?: []), fn ($answer) => $answer !== '')) {
                    $validator->errors()->add('spr_answers', 'The spr answers field is required.');
                }
            } elseif ($questionType === \App\Models\Question::TYPE_MCQ) {
                $choices = $this->input('choices');
                if (is_array($choices)) {
                    $labels = [];
                    $hasEmptyContent = false;
                    foreach ($choices as $choice) {
                        if (! is_array($choice)) {
                            continue;
                        }
                        $label = strtoupper(trim((string) ($choice['label'] ?? '')));
                        $content = trim(strip_tags((string) ($choice['content'] ?? ''), '<img><svg><math><picture><audio><video>'));
                        if ($content === '') {
                            $hasEmptyContent = true;
                        }
                        if ($label !== '') {
                            $labels[] = $label;
                        }
                    }

                    sort($labels);
                    if ($labels !== ['A', 'B', 'C', 'D']) {
                        $validator->errors()->add('choices', 'Multiple choice questions must have four distinct choices (A, B, C, D).');
                    }
                    if ($hasEmptyContent) {
                        $validator->errors()->add('choices', 'Answer choice content cannot be empty.');
                    }

                    $correctChoice = strtoupper(trim((string) $this->input('correct_choice', '')));
                    if (! in_array($correctChoice, ['A', 'B', 'C', 'D'], true) || ! in_array($correctChoice, $labels, true)) {
                        $validator->errors()->add('correct_choice', 'The correct choice must match one of the choices (A, B, C, D).');
                    }
                }
            }

            $domain = (string) $this->input('skill_domain', '');
            $subdomain = trim((string) $this->input('skill_subdomain', ''));

            if ($domain === '' || $subdomain === '' || SatTaxonomy::isValidSubdomain($domain, $subdomain)) {
                return;
            }

            $belongsTo = SatTaxonomy::domainForSubdomain($subdomain);
            $validator->errors()->add('skill_subdomain', $belongsTo !== null
                ? "This skill belongs to \"{$belongsTo}\", not \"{$domain}\"."
                : 'Allowed for '.$domain.': '.implode(', ', SatTaxonomy::subdomains($domain)).'.');
        });
    }
}
