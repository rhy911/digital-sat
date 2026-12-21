<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property ?Carbon $resolved_at
 * @property-read ?User $reporter
 * @property-read ?User $resolver
 * @property-read ?Question $question
 */
class QuestionReport extends Model
{
    public const CATEGORY_LABELS = [
        'typo' => 'Typo or wording issue',
        'media_math' => 'Broken image or math display',
        'answer_explanation' => 'Answer key or explanation issue',
    ];

    public const STATUSES = ['open', 'resolved', 'dismissed'];

    protected $fillable = [
        'user_id',
        'question_id',
        'user_test_id',
        'practice_drill_id',
        'category',
        'note',
        'status',
        'resolved_by',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<QuestionReport>  $query
     * @return Builder<QuestionReport>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->role === 'admin') {
            return $query;
        }

        return $query->whereHas('question', fn (Builder $q) => $q->where('created_by', $user->id));
    }

    public function isVisibleTo(User $user): bool
    {
        if ($user->role === 'admin') {
            return true;
        }

        $question = $this->relationLoaded('question') ? $this->question : $this->question()->first();

        return $question !== null && (int) $question->created_by === (int) $user->id;
    }

    /** @return BelongsTo<User, $this> */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /** @return BelongsTo<Question, $this> */
    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class)->withTrashed();
    }
}
