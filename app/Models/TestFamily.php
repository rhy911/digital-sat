<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property ?int $draft_test_id
 * @property ?int $current_published_test_id
 * @property int $version_counter
 * @property bool $is_published
 * @property ?int $library_order
 * @property ?int $featured_order
 * @property bool $is_featured
 * @property ?string $library_category
 * @property ?Test $draftTest
 * @property ?Test $currentPublishedTest
 */
class TestFamily extends Model
{
    protected static function booted(): void
    {
        static::updating(function (TestFamily $family): void {
            if ($family->isDirty('is_published') && ! $family->is_published
                && ($test = $family->currentPublishedTest) && CommerceOffer::protects($test)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['test' => 'Unlist the commercial offer instead; existing buyers keep access.']);
            }
        });
    }

    protected $fillable = [
        'draft_test_id',
        'current_published_test_id',
        'version_counter',
        'is_published',
        'library_order',
        'featured_order',
        'is_featured',
        'library_category',
    ];

    protected $casts = [
        'draft_test_id' => 'integer',
        'current_published_test_id' => 'integer',
        'version_counter' => 'integer',
        'is_published' => 'boolean',
        'library_order' => 'integer',
        'featured_order' => 'integer',
        'is_featured' => 'boolean',
    ];

    /** @return BelongsTo<Test, $this> */
    public function draftTest(): BelongsTo
    {
        return $this->belongsTo(Test::class, 'draft_test_id')->withTrashed();
    }

    /** @return BelongsTo<Test, $this> */
    public function currentPublishedTest(): BelongsTo
    {
        return $this->belongsTo(Test::class, 'current_published_test_id')->withTrashed();
    }

    /** @return HasMany<Test, $this> */
    public function tests(): HasMany
    {
        return $this->hasMany(Test::class, 'test_family_id');
    }

    /** @return HasMany<Test, $this> */
    public function publishedVersions(): HasMany
    {
        return $this->hasMany(Test::class, 'test_family_id')
            ->whereNotNull('version_number')
            ->orderBy('version_number', 'desc');
    }
}
