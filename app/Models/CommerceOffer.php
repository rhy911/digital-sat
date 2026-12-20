<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class CommerceOffer extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['listed' => 'boolean', 'is_free' => 'boolean'];

    /** @return BelongsTo<Test, $this> */
    public function test(): BelongsTo
    {
        return $this->belongsTo(Test::class)->withTrashed();
    }

    public function currentTest(): ?Test
    {
        $test = $this->test;

        return $test?->test_family_id ? $test->family?->currentPublishedTest : $test;
    }

    public function liveTest(): ?Test
    {
        $test = $this->currentTest();
        if (! $test || $test->trashed() || $test->status !== 'active' || $test->superseded_at !== null
            || ($test->test_family_id && ! $test->family?->is_published)) {
            return null;
        }

        return $test;
    }

    public function isFreeLive(): bool
    {
        return $this->listed && $this->is_free && $this->liveTest() !== null;
    }

    public static function forTest(Test $test, bool $onlyEnabled = true): ?self
    {
        if ($onlyEnabled && ! config('commerce.enabled')) {
            return null;
        }

        return self::query()->where(function (Builder $query) use ($test): void {
            $query->where('test_id', $test->id);
            if ($test->test_family_id) {
                $query->orWhere('test_family_id', $test->test_family_id)
                    ->orWhereHas('test', fn (Builder $q) => $q->where('test_family_id', $test->test_family_id));
            }
        })->first();
    }

    public static function paidTestIds(): QueryBuilder
    {
        return DB::table('commerce_offers as co')
            ->join('tests as original', 'original.id', '=', 'co.test_id')
            ->join('tests as content', fn ($join) => $join->on('content.id', '=', 'co.test_id')
                ->orOn('content.test_family_id', '=', DB::raw('COALESCE(co.test_family_id, original.test_family_id)')))
            ->where(fn (QueryBuilder $query) => $query->where('co.is_free', false)->orWhere('co.listed', false))
            ->select('content.id');
    }

    public static function catalogTestIds(User $user): QueryBuilder
    {
        return DB::table('commerce_offers as co')->join('tests as ct', 'ct.id', '=', 'co.test_id')
            ->leftJoin('test_families as cf', 'cf.id', '=', DB::raw('COALESCE(co.test_family_id, ct.test_family_id)'))
            ->where(function (QueryBuilder $query) use ($user): void {
                $query->where('co.listed', true)->orWhereExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('commerce_accesses as ca')->whereColumn('ca.offer_id', 'co.id')->where('ca.user_id', $user->id))
                    ->orWhereExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('commerce_passes as cp')->whereColumn('cp.offer_id', 'co.id')->where('cp.user_id', $user->id)->whereNull('cp.consumed_at'));
            })->selectRaw('COALESCE(cf.current_published_test_id, co.test_id)');
    }

    public static function unlimitedTestIds(User $user): QueryBuilder
    {
        return DB::table('commerce_offers as co')->join('tests as ct', 'ct.id', '=', 'co.test_id')
            ->leftJoin('test_families as cf', 'cf.id', '=', DB::raw('COALESCE(co.test_family_id, ct.test_family_id)'))
            ->where(fn (QueryBuilder $pub) => $pub->whereNull('cf.id')->orWhere('cf.is_published', true))
            ->where(function (QueryBuilder $query) use ($user): void {
                $query->where(fn (QueryBuilder $free) => $free->where('co.listed', true)->where('co.is_free', true))
                    ->orWhereExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('commerce_accesses as ca')->whereColumn('ca.offer_id', 'co.id')->where('ca.user_id', $user->id));
            })->selectRaw('COALESCE(cf.current_published_test_id, co.test_id)');
    }

    public static function hasUnownedPaidOffers(User $user): bool
    {
        $ownedOfferIds = DB::table('commerce_accesses')->where('user_id', $user->id)->pluck('offer_id');

        return self::where('listed', true)
            ->where('is_free', false)
            ->when($ownedOfferIds->isNotEmpty(), fn (Builder $q) => $q->whereNotIn('id', $ownedOfferIds))
            ->with('test.family.currentPublishedTest')
            ->get()
            ->contains(fn (self $offer) => $offer->liveTest() !== null);
    }

    public static function protects(Test $test): bool
    {
        return self::where('test_id', $test->id)->exists()
            || ($test->test_family_id && self::whereHas('test', fn (Builder $q) => $q->where('test_family_id', $test->test_family_id))->exists());
    }
}
