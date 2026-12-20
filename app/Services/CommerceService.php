<?php

namespace App\Services;

use App\Models\CommerceOffer;
use App\Models\CommerceOrder;
use App\Models\CommercePlan;
use App\Models\CommerceRelease;
use App\Models\Test;
use App\Models\User;
use App\Models\UserTest;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PayOS\Exceptions\APIException;
use PayOS\Models\V2\PaymentRequests\CreatePaymentLinkResponse;
use PayOS\Models\V2\PaymentRequests\PaymentLink;
use PayOS\PayOS;

class CommerceService
{
    public const TOKEN_VALUE_VND = 1000;

    public const TOPUP_SUGGESTIONS = [20000, 50000, 100000, 200000, 500000];

    public const TOPUP_MIN_VND = 20000;

    public const TOPUP_STEP_VND = 10000;

    public const TOPUP_MAX_VND = 10000000;

    public function hasAccess(User $user, CommerceOffer $offer): bool
    {
        return DB::table('commerce_accesses')->where('user_id', $user->id)->where('offer_id', $offer->id)->exists();
    }

    public function hasPass(User $user, CommerceOffer $offer): bool
    {
        return DB::table('commerce_passes')->where('user_id', $user->id)->where('offer_id', $offer->id)->whereNull('consumed_at')->exists();
    }

    public function bypassesPurchase(User $user, Test $test): bool
    {
        return Test::visibleTo($user)->whereKey($test->id)->exists();
    }

    /** @return array{unlimited: bool, has_pass: bool, lifetime_tokens: int, attempt_tokens: int} */
    public function accessState(User $user, CommerceOffer $offer): array
    {
        return $this->accessStatesForOffers($user, collect([$offer]))[(int) $offer->id];
    }

    /**
     * @param  Collection<int, CommerceOffer>  $offers
     * @return array<int, array{unlimited: bool, has_pass: bool, lifetime_tokens: int, attempt_tokens: int}>
     */
    public function accessStatesForOffers(User $user, Collection $offers): array
    {
        if ($offers->isEmpty()) {
            return [];
        }
        $offerIds = $offers->pluck('id')->all();
        $ownedIds = array_flip(DB::table('commerce_accesses')->where('user_id', $user->id)->whereIn('offer_id', $offerIds)->pluck('offer_id')->all());
        $passStats = DB::table('commerce_passes')
            ->where('user_id', $user->id)
            ->whereIn('offer_id', $offerIds)
            ->selectRaw('offer_id, MAX(consumed_at IS NULL) AS has_pass, MAX(consumed_at IS NOT NULL) AS used_pass')
            ->groupBy('offer_id')
            ->get()
            ->keyBy('offer_id');
        $testIds = $offers->map(fn (CommerceOffer $offer) => $offer->currentTest()?->id)->filter()->unique()->values()->all();
        $bypassIds = $testIds === [] ? [] : array_flip(Test::visibleTo($user)->whereIn('tests.id', $testIds)->pluck('tests.id')->all());

        $states = [];
        foreach ($offers as $offer) {
            $passRow = $passStats->get($offer->id);
            $used = (bool) ($passRow->used_pass ?? false);
            $test = $offer->currentTest();
            $states[(int) $offer->id] = [
                'unlimited' => $offer->isFreeLive() || isset($ownedIds[$offer->id]) || ($test && isset($bypassIds[$test->id])),
                'has_pass' => (bool) ($passRow->has_pass ?? false),
                'lifetime_tokens' => $used ? (int) ceil((int) $offer->lifetime_tokens * (100 - (int) $offer->upgrade_discount_percent) / 100) : (int) $offer->lifetime_tokens,
                'attempt_tokens' => (int) ($used ? $offer->retake_tokens : $offer->first_attempt_tokens),
            ];
        }

        return $states;
    }

    /**
     * @param  Collection<int, Test>  $tests
     * @return array<int, array{offer: CommerceOffer, state: array{unlimited: bool, has_pass: bool, lifetime_tokens: int, attempt_tokens: int}}>
     */
    public function accessByTestId(User $user, Collection $tests): array
    {
        if (! config('commerce.enabled') || $tests->isEmpty()) {
            return [];
        }
        $testIds = $tests->pluck('id')->unique()->values()->all();
        $familyIds = $tests->pluck('test_family_id')->filter()->unique()->values()->all();
        $offers = CommerceOffer::with('test.family.currentPublishedTest')
            ->where(function ($query) use ($testIds, $familyIds): void {
                $query->whereIn('test_id', $testIds);
                if ($familyIds !== []) {
                    $query->orWhereIn('test_family_id', $familyIds)
                        ->orWhereHas('test', fn ($q) => $q->whereIn('test_family_id', $familyIds));
                }
            })
            ->orderBy('id')
            ->get();
        if ($offers->isEmpty()) {
            return [];
        }
        $matched = [];
        foreach ($tests as $test) {
            $offer = $offers->first(fn (CommerceOffer $candidate): bool => (int) $candidate->test_id === (int) $test->id
                || ($test->test_family_id && ((int) $candidate->test_family_id === (int) $test->test_family_id || (int) $candidate->test?->test_family_id === (int) $test->test_family_id)));
            if ($offer) {
                $matched[(int) $test->id] = $offer;
            }
        }
        if ($matched === []) {
            return [];
        }
        $states = $this->accessStatesForOffers($user, collect($matched)->unique('id')->values());

        $result = [];
        foreach ($matched as $testId => $offer) {
            $result[$testId] = ['offer' => $offer, 'state' => $states[(int) $offer->id]];
        }

        return $result;
    }

    /** Called inside the practice-creation transaction, after resolving the actual version. */
    public function authorizeNewAttempt(User $user, Test $test, ?string $sectionType): ?int
    {
        $offer = CommerceOffer::forTest($test);
        if (! $offer) {
            return null;
        }
        $state = $this->accessState($user, $offer);
        if ($state['unlimited']) {
            return null;
        }
        abort_if($sectionType !== null, 402, 'Own this test to practice individual sections. Visit the Store to unlock it.');
        $pass = DB::table('commerce_passes')->where('user_id', $user->id)->where('offer_id', $offer->id)->whereNull('consumed_at')->orderBy('id')->lockForUpdate()->first();
        abort_unless($pass !== null, 402, 'Purchase a practice attempt or lifetime access in the Store before starting a new attempt.');

        return (int) $pass->id;
    }

    public function consumePass(?int $passId, UserTest $attempt): void
    {
        if ($passId !== null) {
            $updated = DB::table('commerce_passes')->where('id', $passId)->whereNull('consumed_at')->update([
                'user_test_id' => $attempt->id, 'consumed_at' => now(), 'updated_at' => now(),
            ]);
            abort_unless($updated === 1, 409, 'That practice pass has already been used.');
        }
    }

    /**
     * @param  array{kind:string, method?:string, offer_id?:int|null, plan_id?:int|null, amount_vnd?:int|null, return_url?:string|null}  $input
     * @return array{offer:?CommerceOffer, plan:?CommercePlan, tokens:int, snapshot:array<string, mixed>}
     */
    public function quote(User $user, array $input, bool $lock = false): array
    {
        $snapshot = [];
        $offer = null;
        $plan = null;
        if ($input['kind'] === 'topup') {
            $amount = (int) ($input['amount_vnd'] ?? 0);
            abort_unless(($input['method'] ?? 'payos') === 'payos' && $amount >= self::TOPUP_MIN_VND && $amount <= self::TOPUP_MAX_VND && $amount % self::TOPUP_STEP_VND === 0, 422, 'Choose a top-up of at least 20,000 VND in multiples of 10,000 VND.');
            $tokens = intdiv($amount, self::TOKEN_VALUE_VND);
            $snapshot = ['title' => 'Token top-up'];
            if (! empty($input['return_url'])) {
                $snapshot['return_url'] = (string) $input['return_url'];
            }
        } elseif ($input['kind'] === 'plan') {
            $plan = CommercePlan::whereKey($input['plan_id'] ?? 0)->where('listed', true)->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
            $this->assertPlanAvailable($user, (int) $plan->tests_per_release);
            abort_if(CommerceOrder::where('user_id', $user->id)->where('kind', 'plan')->whereIn('status', ['pending', 'review'])->exists(), 409, 'You already have a plan order awaiting payment or review.');
            $tokens = (int) $plan->price_tokens;
            $snapshot = ['title' => $plan->name, 'months' => (int) $plan->months, 'quantity' => (int) $plan->tests_per_release];
        } else {
            abort_unless(in_array($input['kind'], ['lifetime', 'attempt'], true), 422);
            $offer = CommerceOffer::whereKey($input['offer_id'] ?? 0)->where('listed', true)->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
            $test = $this->availableTest($offer);
            $state = $this->accessState($user, $offer);
            abort_if($state['unlimited'], 409, 'You already have access to this test.');
            abort_unless(in_array($test->test_type, [Test::TYPE_FULL, Test::TYPE_ADAPTIVE_FULL], true) || $input['kind'] === 'lifetime', 422, 'Practice passes are available for full tests only.');
            abort_if($input['kind'] === 'attempt' && $state['has_pass'], 409, 'Use your unused practice pass before buying another.');
            abort_if(CommerceOrder::where('user_id', $user->id)->where('offer_id', $offer->id)->whereIn('status', ['pending', 'review'])->exists(), 409, 'An order for this test is already awaiting payment or review.');
            $tokens = $input['kind'] === 'lifetime' ? $state['lifetime_tokens'] : $state['attempt_tokens'];
            $snapshot = ['title' => $test->title, 'test_id' => $test->id, 'upgrade_discount_percent' => $state['lifetime_tokens'] < (int) $offer->lifetime_tokens ? (int) $offer->upgrade_discount_percent : 0];
        }
        abort_unless($tokens > 0, 422, 'This product has no valid price.');

        return compact('offer', 'plan', 'tokens', 'snapshot');
    }

    /** @param array{kind:string, method:string, idempotency_key:string, offer_id?:int|null, plan_id?:int|null, amount_vnd?:int|null, quoted_tokens?:int|null, return_url?:string|null} $input */
    public function purchase(User $user, array $input): CommerceOrder
    {
        abort_unless(config('commerce.enabled') && ! $user->is_guest && $user->hasVerifiedEmail(), 403);
        $order = DB::transaction(function () use ($user, $input): CommerceOrder {
            $owner = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $existing = CommerceOrder::where('user_id', $user->id)->where('idempotency_key', $input['idempotency_key'])->first();
            if ($existing) {
                abort_unless($existing->kind === $input['kind'] && $existing->method === $input['method']
                    && (int) $existing->offer_id === (int) ($input['offer_id'] ?? 0)
                    && (int) $existing->plan_id === (int) ($input['plan_id'] ?? 0)
                    && ($input['kind'] !== 'topup' || (int) $existing->amount_vnd === (int) ($input['amount_vnd'] ?? 0)), 409, 'This purchase reference is already used for a different order.');

                return $existing;
            }
            ['offer' => $offer, 'plan' => $plan, 'tokens' => $tokens, 'snapshot' => $snapshot] = $this->quote($owner, $input, lock: true);
            abort_if(isset($input['quoted_tokens']) && (int) $input['quoted_tokens'] !== $tokens, 409, 'The price has changed. Review the updated total before confirming again.');
            abort_unless(in_array($input['method'], ['tokens', 'payos'], true), 422);
            if ($input['method'] === 'payos') {
                $this->assertPaymentsConfigured();
            }
            $order = CommerceOrder::create([
                'ulid' => (string) Str::ulid(), 'user_id' => $owner->id, 'offer_id' => $offer?->id, 'plan_id' => $plan?->id,
                'kind' => $input['kind'], 'method' => $input['method'], 'tokens' => $tokens,
                'amount_vnd' => $tokens * self::TOKEN_VALUE_VND,
                'idempotency_key' => $input['idempotency_key'], 'snapshot' => $snapshot, 'status' => 'pending',
            ]);
            if ($input['method'] === 'tokens') {
                $this->changeBalance($owner, -$tokens, 'Purchase '.$order->ulid, $order);
                $this->fulfill($order, $owner);
            }

            return $order;
        }, 3);

        if ($order->method === 'payos' && $order->status === 'pending' && ! $order->checkout_url) {
            $this->createPaymentLink($order);
        }

        return $order->refresh();
    }

    /** Caller locks the user first; ledger entry and balance are committed together. */
    private function changeBalance(User $user, int $delta, string $reason, ?CommerceOrder $order = null, ?User $actor = null): void
    {
        $balance = (int) $user->getAttribute('token_balance') + $delta;
        if ($balance < 0) {
            throw ValidationException::withMessages(['tokens' => 'Your token balance is too low. Top up or pay directly.']);
        }
        DB::table('commerce_token_entries')->insert([
            'user_id' => $user->id, 'order_id' => $order?->id, 'tokens' => $delta, 'balance_after' => $balance,
            'reason' => $reason, 'actor_id' => $actor?->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $user->forceFill(['token_balance' => $balance])->save();
    }

    public function adjustBalance(User $actor, User $user, int $delta, string $reason): void
    {
        abort_unless($actor->role === 'admin', 403);
        DB::transaction(function () use ($actor, $user, $delta, $reason): void {
            $owner = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->changeBalance($owner, $delta, $reason, actor: $actor);
        });
    }

    private function fulfill(CommerceOrder $order, User $owner): void
    {
        if ($order->fulfilled_at) {
            return;
        }
        if ($order->kind === 'topup') {
            $this->changeBalance($owner, (int) $order->tokens, 'Top-up '.$order->ulid, $order);
        } elseif ($order->kind === 'lifetime') {
            abort_if(DB::table('commerce_accesses')->where('user_id', $owner->id)->where('offer_id', $order->offer_id)->exists(), 409, 'This test has already been unlocked.');
            DB::table('commerce_accesses')->insertOrIgnore(['user_id' => $owner->id, 'offer_id' => $order->offer_id, 'order_id' => $order->id, 'created_at' => now(), 'updated_at' => now()]);
        } elseif ($order->kind === 'attempt') {
            DB::table('commerce_passes')->insert(['user_id' => $owner->id, 'offer_id' => $order->offer_id, 'order_id' => $order->id, 'created_at' => now(), 'updated_at' => now()]);
        } elseif ($order->kind === 'plan') {
            $this->assertPlanAvailable($owner, (int) $order->snapshot['quantity']);
            $start = now();
            $months = (int) $order->snapshot['months'];
            $enrollmentId = DB::table('commerce_enrollments')->insertGetId([
                'user_id' => $owner->id, 'plan_id' => $order->plan_id, 'order_id' => $order->id,
                'starts_at' => $start, 'ends_at' => $start->copy()->addMonthsNoOverflow($months), 'created_at' => now(), 'updated_at' => now(),
            ]);
            for ($period = 0; $period < $months; $period++) {
                DB::table('commerce_deliveries')->insert([
                    'enrollment_id' => $enrollmentId, 'period' => $period, 'due_at' => $start->copy()->addMonthsNoOverflow($period),
                    'quantity' => $order->snapshot['quantity'], 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $delivery = DB::table('commerce_deliveries')->where('enrollment_id', $enrollmentId)->where('period', 0)->first();
            abort_unless($this->deliver((int) $delivery->id), 409, 'The first release is no longer available. Please contact the center.');
        }
        $order->forceFill(['status' => 'paid', 'fulfilled_at' => now(), 'review_reason' => null])->save();
    }

    public function availableTest(CommerceOffer $offer): Test
    {
        $test = $offer->liveTest();
        abort_unless($test !== null, 409, 'This test is not available for purchase.');

        return $test;
    }

    private function assertPlanAvailable(User $user, int $quantity): void
    {
        abort_if(DB::table('commerce_enrollments')->where('user_id', $user->id)->where('ends_at', '>', now())->exists(), 409, 'Finish your active plan before buying another.');
        abort_unless(count($this->releaseOffers($user, now()->format('Y-m'), $quantity)) === $quantity, 409, 'The current release is not ready for your account. Please contact the center.');
    }

    /** @return list<int> */
    private function releaseOffers(User $user, string $month, int $quantity): array
    {
        $release = CommerceRelease::where('month', $month)->where('published', true)->first();
        if (! $release) {
            return [];
        }
        $owned = DB::table('commerce_accesses')->where('user_id', $user->id)->pluck('offer_id')->map(fn ($id) => (int) $id)->all();
        $candidates = array_values(array_unique(array_merge($release->offer_ids, $release->replacement_offer_ids)));
        $offersById = $candidates === [] ? collect() : CommerceOffer::whereIn('id', $candidates)->with('test.family.currentPublishedTest')->get()->keyBy('id');
        $selected = [];
        foreach ($candidates as $id) {
            $offer = $offersById->get((int) $id);
            if (! $offer || $offer->is_free || in_array((int) $id, $owned, true) || ! $offer->liveTest()) {
                continue;
            }
            $selected[] = (int) $id;
            if (count($selected) === $quantity) {
                break;
            }
        }

        return $selected;
    }

    public function deliver(int $deliveryId): bool
    {
        $candidate = DB::table('commerce_deliveries as d')->join('commerce_enrollments as e', 'e.id', '=', 'd.enrollment_id')->where('d.id', $deliveryId)->select('e.user_id')->first();
        if (! $candidate) {
            return false;
        }

        return DB::transaction(function () use ($candidate, $deliveryId): bool {
            $user = User::whereKey($candidate->user_id)->lockForUpdate()->firstOrFail();
            $delivery = DB::table('commerce_deliveries')->where('id', $deliveryId)->lockForUpdate()->first();
            if (! $delivery || $delivery->delivered_at || Carbon::parse($delivery->due_at)->isFuture()) {
                return false;
            }
            $enrollment = DB::table('commerce_enrollments')->where('id', $delivery->enrollment_id)->first();
            $ids = $this->releaseOffers($user, Carbon::parse($delivery->due_at)->format('Y-m'), (int) $delivery->quantity);
            if (count($ids) !== (int) $delivery->quantity) {
                $error = 'Not enough published, unowned tests in this release or its replacement list.';
                if ($delivery->error !== $error) {
                    Log::warning('Commerce delivery needs attention.', ['delivery_id' => $deliveryId, 'reason' => $error]);
                }
                DB::table('commerce_deliveries')->where('id', $deliveryId)->update(['error' => $error, 'updated_at' => now()]);

                return false;
            }
            foreach ($ids as $id) {
                DB::table('commerce_accesses')->insertOrIgnore(['user_id' => $user->id, 'offer_id' => $id, 'order_id' => $enrollment->order_id, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('commerce_deliveries')->where('id', $deliveryId)->update([
                'offer_ids' => json_encode($ids, JSON_THROW_ON_ERROR), 'delivered_at' => now(), 'error' => null, 'updated_at' => now(),
            ]);

            return true;
        }, 3);
    }

    /** @return list<array{key: string, label: string, shortLabel: string, detail: string, href: string, external: bool}> */
    public static function supportChannels(): array
    {
        $zalo = trim((string) config('commerce.support.zalo'));
        $facebook = trim((string) config('commerce.support.facebook'));
        $phone = trim((string) config('commerce.support.phone'));
        $email = trim((string) config('commerce.support.email'));

        $channels = [];
        if ($zalo !== '') {
            $channels[] = ['key' => 'zalo', 'label' => 'Zalo', 'shortLabel' => 'Zalo support', 'detail' => 'Message the center directly', 'href' => str_starts_with($zalo, 'http') ? $zalo : 'https://zalo.me/'.ltrim($zalo, '@/'), 'external' => true];
        }
        if ($facebook !== '') {
            $channels[] = ['key' => 'facebook', 'label' => 'Facebook', 'shortLabel' => 'Facebook', 'detail' => 'Connect on our page', 'href' => str_starts_with($facebook, 'http') ? $facebook : 'https://facebook.com/'.ltrim($facebook, '@/'), 'external' => true];
        }
        if ($phone !== '') {
            $channels[] = ['key' => 'phone', 'label' => 'Phone', 'shortLabel' => $phone, 'detail' => $phone, 'href' => 'tel:'.preg_replace('/[^+\d]/', '', $phone), 'external' => false];
        }
        if ($email !== '') {
            $channels[] = ['key' => 'email', 'label' => 'Email', 'shortLabel' => $email, 'detail' => $email, 'href' => 'mailto:'.$email, 'external' => false];
        }

        return $channels;
    }

    public function assertPaymentsConfigured(): void
    {
        abort_unless(config('commerce.payments_enabled') && config('commerce.payos.client_id') && config('commerce.payos.api_key') && config('commerce.payos.checksum_key'), 503, 'Online payments are not available yet. Please contact the center.');
    }

    public function payos(): PayOS
    {
        $this->assertPaymentsConfigured();

        return new PayOS(clientId: (string) config('commerce.payos.client_id'), apiKey: (string) config('commerce.payos.api_key'), checksumKey: (string) config('commerce.payos.checksum_key'));
    }

    private function createPaymentLink(CommerceOrder $order): void
    {
        try {
            $link = $this->payos()->paymentRequests->create([
                'orderCode' => (int) $order->id, 'amount' => (int) $order->amount_vnd, 'description' => 'SAT'.$order->id,
                'returnUrl' => route('commerce.orders.show', $order->ulid), 'cancelUrl' => route('commerce.orders.show', $order->ulid),
                'expiredAt' => now()->addMinutes(30)->timestamp,
            ]);
            if ($link instanceof CreatePaymentLinkResponse) {
                $order->forceFill(['checkout_url' => $link->checkoutUrl])->save();
            }
        } catch (\Throwable $exception) {
            // The provider may have created the link before a network timeout. Keep
            // the order pending so reconciliation can recover the same order code.
            Log::warning('Commerce checkout could not create a payment link.', ['order_id' => $order->id, 'exception' => $exception::class]);
        }
    }

    public function confirmPayment(int $orderId, int $amount, string $reference): void
    {
        $candidate = CommerceOrder::find($orderId);
        if (! $candidate || $candidate->method !== 'payos') {
            return;
        }
        DB::transaction(function () use ($candidate, $amount, $reference): void {
            $owner = User::whereKey($candidate->user_id)->lockForUpdate()->firstOrFail();
            $order = CommerceOrder::whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            if ($order->fulfilled_at || in_array($order->status, ['review', 'refunded'], true)) {
                return;
            }
            if ($order->status === 'failed') {
                $order->forceFill(['status' => 'review', 'review_reason' => 'Payment received after checkout was cancelled or expired.'])->save();

                return;
            }
            if ($amount !== (int) $order->amount_vnd || $reference === '') {
                $order->forceFill(['status' => 'review', 'review_reason' => 'Payment amount or reference does not match the order.'])->save();

                return;
            }
            if (CommerceOrder::where('provider_reference', $reference)->where('id', '!=', $order->id)->exists()) {
                $order->forceFill(['status' => 'review', 'review_reason' => 'Payment reference already belongs to another order.'])->save();

                return;
            }
            $order->forceFill(['provider_reference' => $reference])->save();
            try {
                DB::transaction(fn () => $this->fulfill($order, $owner));
            } catch (\Throwable $exception) {
                $order->refresh()->forceFill(['status' => 'review', 'review_reason' => 'Payment received; fulfillment needs review.'])->save();
                Log::warning('Commerce paid order needs attention.', ['order_id' => $order->id, 'exception' => $exception::class]);
            }
        }, 3);
    }

    public function reconcile(CommerceOrder $order): void
    {
        if ($order->method !== 'payos' || $order->status !== 'pending') {
            return;
        }
        try {
            $payment = $this->payos()->paymentRequests->get((int) $order->id);
        } catch (APIException $exception) {
            if ($exception->status === 404) {
                $this->createPaymentLink($order);

                return;
            }
            throw $exception;
        }
        if (! $payment instanceof PaymentLink) {
            return;
        }
        if ($payment->status->value === 'PAID') {
            $this->confirmPayment((int) $order->id, (int) $payment->amountPaid, 'payos:'.$order->id);
        } elseif ($payment->status->value === 'UNDERPAID') {
            CommerceOrder::whereKey($order->id)->where('status', 'pending')->whereNull('fulfilled_at')
                ->update(['status' => 'review', 'review_reason' => 'Partial payment received; verify the bank payment before fulfillment.']);
        } elseif (in_array($payment->status->value, ['CANCELLED', 'EXPIRED'], true)) {
            CommerceOrder::whereKey($order->id)->where('status', 'pending')->whereNull('fulfilled_at')->update(['status' => 'failed']);
        } elseif (! $order->checkout_url && preg_match('/^[A-Za-z0-9_-]+$/', $payment->id)) {
            $order->forceFill(['checkout_url' => 'https://pay.payos.vn/web/'.$payment->id])->save();
        }
    }
}
