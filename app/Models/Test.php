<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Test extends Model
{
    use SoftDeletes;

    public const TYPE_FULL = 'full_length';

    public const TYPE_ADAPTIVE_FULL = 'adaptive_full_length';

    public const TYPE_SECTION_ONLY = 'section_only';

    public const TYPE_MODULE_ONLY = 'module_only';

    public const TYPE_SHORT = 'short_test';

    public const TYPE_CUSTOM = 'custom_test';

    /** @return array<string, string> */
    public static function libraryTypeOptions(): array
    {
        return [
            self::TYPE_FULL => 'Full Length',
            self::TYPE_ADAPTIVE_FULL => 'Adaptive Full Length',
            self::TYPE_SHORT => 'Short Test',
            self::TYPE_SECTION_ONLY => 'Section Only',
            self::TYPE_MODULE_ONLY => 'Module Only',
            self::TYPE_CUSTOM => 'Custom Test',
        ];
    }

    protected $fillable = [
        'test_family_id',
        'version_number',
        'published_at',
        'superseded_at',
        'has_unpublished_changes',
        'title',
        'description',
        'test_type',
        'total_duration_minutes',
        'break_duration_minutes',
        'status',
        'created_by',
        'is_public',
        'library_order',
        'featured_order',
        'is_featured',
        'library_category',
        'deletion_batch_id',
    ];

    protected $casts = [
        'is_public' => 'boolean',
        'is_featured' => 'boolean',
        'library_order' => 'integer',
        'featured_order' => 'integer',
        'has_unpublished_changes' => 'boolean',
        'published_at' => 'datetime',
        'superseded_at' => 'datetime',
        'version_number' => 'integer',
        'test_family_id' => 'integer',
    ];

    protected static function booted()
    {
        static::creating(function ($test) {
            if (empty($test->ulid)) {
                $test->ulid = (string) \Illuminate\Support\Str::ulid();
            }
        });

        static::deleting(function ($test) {
            if ($test->test_family_id && $test->version_number === null) {
                $family = TestFamily::where('id', $test->test_family_id)->lockForUpdate()->first();
                if ($family) {
                    $family->update(['is_published' => false]);
                }
            }
        });
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @param Builder<Test> $query
     * @param ?User $user
     * @return Builder<Test>
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if (! $user) {
            return $query->where('is_public', true);
        }
        if ($user->role === 'admin') {
            return $query;
        }

        return $query->where(function ($q) use ($user) {
            $q->where('created_by', $user->id)
                ->orWhere('is_public', true)
                ->orWhereHas('shares', fn ($shares) => $shares->where('user_id', $user->id))
                ->orWhereHas('family.draftTest', fn ($draft) => $draft->where('created_by', $user->id)->orWhereHas('shares', fn ($s) => $s->where('user_id', $user->id)));
            if ($user->role === 'student') {
                $q->orWhereHas('classrooms', fn ($classrooms) => $classrooms->whereHas(
                    'activeMemberships', fn ($memberships) => $memberships->where('student_id', $user->id)
                ));
            }
        });
    }

    /**
     * @param Builder<Test> $query
     * @param User $user
     * @return Builder<Test>
     */
    public function scopeAssignableTo(Builder $query, User $user): Builder
    {
        return $query->where('status', 'active')
            ->whereNull('superseded_at')
            ->where(function ($q) {
                $q->whereNull('test_family_id')
                    ->orWhere(function ($fq) {
                        $fq->whereNotNull('version_number')
                            ->whereHas('family', fn ($f) => $f->where('is_published', true)->whereColumn('current_published_test_id', 'tests.id'));
                    });
            })
            ->where(function ($q) use ($user) {
                if ($user->role === 'admin') {
                    return;
                }
                $q->where('created_by', $user->id)
                    ->orWhereHas('shares', fn ($shares) => $shares->where('user_id', $user->id))
                    ->orWhereHas('family.draftTest', fn ($draft) => $draft->where('created_by', $user->id)->orWhereHas('shares', fn ($s) => $s->where('user_id', $user->id)));
            });
    }

    /** @return HasMany<Section, $this> */
    public function sections(): HasMany
    {
        return $this->hasMany(Section::class)->orderBy('order');
    }

    /** @return HasMany<UserTest, $this> */
    public function userTests(): HasMany
    {
        return $this->hasMany(UserTest::class);
    }

    /** @return HasMany<Assignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(Assignment::class);
    }

    /** @return HasMany<ExamSession, $this> */
    public function examSessions(): HasMany
    {
        return $this->hasMany(ExamSession::class);
    }

    /** @return BelongsToMany<Classroom, $this> */
    public function classrooms(): BelongsToMany
    {
        return $this->belongsToMany(Classroom::class, 'classroom_tests');
    }

    public function totalQuestions(): int
    {
        return (int) \Illuminate\Support\Facades\DB::table('module_questions')
            ->join('section_modules', 'section_modules.module_id', '=', 'module_questions.module_id')
            ->join('sections', 'sections.id', '=', 'section_modules.section_id')
            ->join('modules', 'modules.id', '=', 'module_questions.module_id')
            ->join('questions', 'questions.id', '=', 'module_questions.question_id')
            ->where('sections.test_id', $this->id)
            ->whereNull('sections.deleted_at')
            ->whereNull('modules.deleted_at')
            ->whereNull('questions.deleted_at')
            ->distinct()
            ->count('module_questions.question_id');
    }

    /** @return HasMany<TestShare, $this> */
    public function shares(): HasMany
    {
        return $this->hasMany(TestShare::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function sharedTeachers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'test_shares')
            ->withPivot('shared_by')
            ->withTimestamps();
    }

    /** @return BelongsTo<TestFamily, $this> */
    public function family(): BelongsTo
    {
        return $this->belongsTo(TestFamily::class, 'test_family_id');
    }

    public function isDraft(): bool
    {
        return $this->version_number === null;
    }

    public function isPublishedVersion(): bool
    {
        return $this->version_number !== null;
    }

    public function isCurrentPublished(): bool
    {
        return (bool) ($this->family && $this->family->current_published_test_id === $this->id);
    }

    public function isSuperseded(): bool
    {
        return $this->superseded_at !== null;
    }

    private function resolvedFamily(): ?TestFamily
    {
        return $this->test_family_id ? $this->family : null;
    }

    public function libraryOrder(): ?int
    {
        $family = $this->resolvedFamily();

        return $family ? ($family->library_order ?? $this->library_order) : $this->library_order;
    }

    public function featuredOrder(): ?int
    {
        $family = $this->resolvedFamily();

        return $family
            ? ($family->featured_order ?? $this->featured_order ?? $family->library_order ?? $this->library_order)
            : ($this->featured_order ?? $this->library_order);
    }

    public function isLibraryFeatured(): bool
    {
        $family = $this->resolvedFamily();

        return $family ? (bool) $family->is_featured : (bool) $this->is_featured;
    }

    public function libraryCategory(): ?string
    {
        $family = $this->resolvedFamily();

        return $family ? ($family->library_category ?? $this->library_category) : $this->library_category;
    }

    public function libraryUploadedAt(): ?\Carbon\Carbon
    {
        $family = $this->resolvedFamily();
        if ($family !== null) {
            $draftCreatedAt = $family->draftTest?->created_at;
            if ($draftCreatedAt !== null) {
                return $draftCreatedAt;
            }
            if ($family->created_at !== null) {
                return $family->created_at;
            }
        }

        return $this->created_at;
    }

    /**
     * @return array{version_number: ?int, latest_version_number: ?int, has_newer_version: bool, has_unpublished_changes: bool, can_switch_version: bool, is_published: bool}
     */
    public function versionMetadata(?int $contextAttemptsCount = null): array
    {
        $family = $this->family;
        $currentPublished = $family?->currentPublishedTest;
        $currentVersion = $this->version_number;
        $latestVersion = $currentPublished?->version_number;
        $hasNewer = $latestVersion !== null && ($currentVersion === null || $currentVersion < $latestVersion);
        $canSwitch = $hasNewer && ($contextAttemptsCount === 0);

        return [
            'version_number' => $currentVersion,
            'latest_version_number' => $latestVersion,
            'has_newer_version' => $hasNewer,
            'has_unpublished_changes' => (bool) ($family?->draftTest?->has_unpublished_changes),
            'can_switch_version' => $canSwitch,
            'is_published' => (bool) ($family?->is_published),
        ];
    }

    public function isPreview(): bool
    {
        return $this->title === 'Test Preview';
    }

    public function isStructurallyComplete(): bool
    {
        $this->loadMissing('sections.modules.questions');

        return $this->sections->isNotEmpty()
            && $this->sections->every(fn ($section) => $section->modules->isNotEmpty()
                && $section->modules->every(fn ($module) => $module->questions->isNotEmpty()));
    }

    /**
     * Recalculate and save the total duration based on modules' durations.
     */
    public function refreshTotalDuration(): int
    {
        $total = 0;

        // Always reload fresh relations to reflect database state after cloning or structural changes.
        $this->unsetRelation('sections');
        $this->load('sections.modules');

        foreach ($this->sections as $section) {
            // Sum duration of unique module numbers in this section
            // In Digital SAT, Section 1 has Mod 1 (32m) and Mod 2 (32m)
            // Even if there are multiple versions of Mod 2 (Easy/Hard), they share the same duration.
            $sectionDuration = $section->modules
                ->unique('module_number')
                ->sum('duration_minutes');

            $total += $sectionDuration;
        }

        // Update the stored value
        $this->total_duration_minutes = $total;
        $this->save();

        return $total;
    }

    /** @return HasMany<ScoreConversion, $this> */
    public function scoreConversions(): HasMany
    {
        return $this->hasMany(ScoreConversion::class);
    }

    /** @return HasMany<ScoreConversionSet, $this> */
    public function scoreConversionSets(): HasMany
    {
        return $this->hasMany(ScoreConversionSet::class);
    }

    /** @return HasOne<ScoreConversionSet, $this> */
    public function approvedScoreConversionSet(): HasOne
    {
        return $this->hasOne(ScoreConversionSet::class)
            ->where('status', ScoreConversionSet::STATUS_APPROVED)
            ->latestOfMany('version');
    }
}
