<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property string $question_type
 * @property ?int $module_position
 * @property ?string $section_type
 * @property ?float $irt_a
 * @property ?float $irt_b
 * @property ?float $irt_c
 * @property ?string $irt_calibration_status
 * @property ?string $external_id
 * @property-read object{position?: int}|null $pivot
 * @property-read ?Passage $passage
 * @property-read ?QuestionExplanation $explanation
 */
class Question extends Model
{
    use SoftDeletes;

    public const TYPE_MCQ = 'multiple_choice';

    public const TYPE_SPR = 'student_produced_response';

    protected static function booted()
    {
        static::creating(function ($question) {
            // Provisional priors for new items; explicit calibration values always win.
            if ($question->irt_a === null) {
                $question->irt_a = $question->question_type === self::TYPE_SPR ? 1.3 : 0.9;
            }
            if ($question->irt_c === null) {
                $question->irt_c = $question->question_type === self::TYPE_SPR ? 0.0 : 0.25;
            }
            if ($question->irt_b === null) {
                $question->irt_b = self::provisionalIrtB($question->difficulty);
            }
            if ($question->irt_calibration_status === null) {
                $question->irt_calibration_status = 'provisional';
            }
        });
    }

    public static function provisionalIrtB(?string $difficulty): float
    {
        return match ($difficulty) {
            'easy' => -1.2,
            'hard' => 1.4,
            default => 0.0,
        };
    }

    /** @param array<string, mixed> $attrs */
    public static function syncProvisionalIrt(array &$attrs, ?self $existing = null): void
    {
        $requestedProvisional = ($attrs['irt_calibration_status'] ?? null) === 'provisional';
        $hasExplicitIrt = false;
        foreach (['irt_a', 'irt_b', 'irt_c'] as $param) {
            if (! array_key_exists($param, $attrs) || $attrs[$param] === null || $attrs[$param] === '') {
                unset($attrs[$param]);
                continue;
            }

            $incoming = (float) $attrs[$param];
            $isChanged = $existing === null
                || $existing->$param === null
                || abs($incoming - (float) $existing->$param) > 1e-6;

            if ($isChanged) {
                $attrs[$param] = $incoming;
                $hasExplicitIrt = true;
            } else {
                unset($attrs[$param]);
            }
        }

        if ($existing !== null && $hasExplicitIrt) {
            $attrs['irt_calibration_status'] = 'calibrated';

            return;
        }

        if ($requestedProvisional) {
            $attrs['irt_calibration_status'] = 'provisional';
            if ($existing !== null
                && isset($attrs['difficulty'])
                && $attrs['difficulty'] !== $existing->difficulty
            ) {
                $attrs['irt_b'] = self::provisionalIrtB((string) $attrs['difficulty']);
            }

            return;
        }

        if ($hasExplicitIrt) {
            $attrs['irt_calibration_status'] = 'calibrated';

            return;
        }

        if ($existing !== null
            && isset($attrs['difficulty'])
            && $attrs['difficulty'] !== $existing->difficulty
            && $existing->irt_calibration_status !== 'calibrated'
        ) {
            $attrs['irt_b'] = self::provisionalIrtB((string) $attrs['difficulty']);
        }
    }

    protected $fillable = [
        'passage_id',
        'paired_passage_id',
        'stem',
        'question_type',
        'difficulty',
        'is_pretest',
        'is_complete',
        'is_snapshot',
        'canonical_question_id',
        'deletion_batch_id',
        'section_type',
        'skill_domain',
        'skill_subdomain',
        'expected_time',
        'spr_hint',
        'calculator_allowed',
        'irt_a',
        'irt_b',
        'irt_c',
        'irt_calibration_status',
        'irt_calibration_version',
        'external_id',
        'created_by',
    ];

    protected $casts = [
        'calculator_allowed' => 'boolean',
        'is_pretest' => 'boolean',
        'is_complete' => 'boolean',
        'is_snapshot' => 'boolean',
        'canonical_question_id' => 'integer',
        'expected_time' => 'integer',
        'irt_a' => 'float',
        'irt_b' => 'float',
        'irt_c' => 'float',
    ];

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @param Builder<Question> $query
     * @param ?User $user
     * @return Builder<Question>
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        $query->where('questions.is_snapshot', false);

        if (! $user) {
            return $query->whereHas('modules', function ($m) {
                $m->where('is_public', true);
            });
        }
        if ($user->role === 'admin') {
            return $query;
        }

        return $query->where(function ($q) use ($user) {
            $q->where('questions.created_by', $user->id)
                ->orWhereHas('modules', function (Builder $m) use ($user) {
                    /** @var Builder<Module> $m */
                    $m->visibleTo($user);
                });
        });
    }

    /**
     * @param Builder<Question> $query
     * @return Builder<Question>
     */
    public function scopeExcludeSnapshots(Builder $query): Builder
    {
        return $query->where('questions.is_snapshot', false);
    }

    /** @return BelongsTo<Question, $this> */
    public function canonicalQuestion(): BelongsTo
    {
        return $this->belongsTo(Question::class, 'canonical_question_id');
    }

    /** @return HasMany<Question, $this> */
    public function snapshots(): HasMany
    {
        return $this->hasMany(Question::class, 'canonical_question_id');
    }

    /** @return BelongsTo<Passage, $this> */
    public function passage(): BelongsTo
    {
        return $this->belongsTo(Passage::class);
    }

    /** @return HasMany<AnswerChoice, $this> */
    public function answerChoices(): HasMany
    {
        return $this->hasMany(AnswerChoice::class);
    }

    /** @return HasOne<QuestionExplanation, $this> */
    public function explanation(): HasOne
    {
        return $this->hasOne(QuestionExplanation::class);
    }

    /** @return HasMany<QuestionMedia, $this> */
    public function media(): HasMany
    {
        return $this->hasMany(QuestionMedia::class);
    }

    /** @return HasMany<SprCorrectAnswer, $this> */
    public function sprCorrectAnswers(): HasMany
    {
        return $this->hasMany(SprCorrectAnswer::class);
    }

    /** @return BelongsToMany<Module, $this> */
    public function modules(): BelongsToMany
    {
        return $this->belongsToMany(Module::class, 'module_questions')
            ->withPivot('position');
    }
}
