<?php

namespace App\Models;

use App\Support\SatTaxonomy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property array<string, ?string>|null $filters
 * @property array<int, int> $question_ids
 * @property array<int|string, array{answer?: string, is_correct?: bool, checked_at?: string}>|null $answers
 */
class PracticeDrill extends Model
{
    use HasUlids;
    use MassPrunable;

    protected $fillable = [
        'ulid',
        'user_id',
        'source',
        'section_type',
        'filters',
        'question_ids',
        'answers',
        'correct_count',
        'total_questions',
        'status',
        'completed_at',
    ];

    protected $casts = [
        'filters' => 'array',
        'question_ids' => 'array',
        'answers' => 'array',
        'completed_at' => 'datetime',
    ];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()
            ->where('status', 'in_progress')
            ->where('updated_at', '<', now()->subDays(30));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function answeredCount(): int
    {
        return is_array($this->answers) ? count($this->answers) : 0;
    }

    public function accuracyPercent(): ?int
    {
        if ($this->total_questions <= 0) {
            return null;
        }

        return (int) round(($this->correct_count / $this->total_questions) * 100);
    }

    public function sectionLabel(): string
    {
        return match ($this->section_type) {
            'reading_writing' => 'Reading & Writing',
            'math' => 'Math',
            default => 'Mixed sections',
        };
    }

    public function summaryLabel(): string
    {
        $parts = [$this->source === 'missed' ? 'Missed questions' : $this->sectionLabel()];
        $domain = is_array($this->filters) ? trim((string) ($this->filters['domain'] ?? '')) : '';
        if ($domain !== '') {
            $parts[] = SatTaxonomy::domainLabel($domain);
        } elseif ($this->source === 'missed' && $this->section_type) {
            $parts[] = $this->sectionLabel();
        }
        $difficulty = is_array($this->filters) ? trim((string) ($this->filters['difficulty'] ?? '')) : '';
        if ($difficulty !== '') {
            $parts[] = ucfirst($difficulty);
        }

        return implode(' · ', $parts);
    }
}
