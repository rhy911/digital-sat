@php
    $initialTopupVnd = (int) old('amount_vnd', $prefillAmount ?? 50000);
    $showDeliveries = $deliveries->isNotEmpty() || $hasPlans;
    $paymentsEnabled = (bool) config('commerce.payments_enabled');
    $referralTokens = (int) config('commerce.referral_tokens', 0);
@endphp
<x-commerce.shell title="Wallet and purchases" :user="$user" active="wallet">
    <header class="commerce-heading">
        <div><h1>Wallet and purchases</h1><p>Your practice access, token balance and upcoming deliveries in one place.</p></div>
        <div class="commerce-balance"><span>Available balance</span><strong>{{ number_format($user->token_balance) }} tokens</strong><small>{{ number_format($user->token_balance * \App\Services\CommerceService::TOKEN_VALUE_VND) }} VND · No expiry</small></div>
    </header>
    <nav class="commerce-section-nav" aria-label="Wallet sections"><a href="#your-tests">Your tests</a><a href="#topup">Top up</a>@if($showDeliveries)<a href="#deliveries">Deliveries</a>@endif<a href="#orders">Orders</a><a href="#token-history">Token history</a>@if($referralTokens > 0)<a href="#referral">Refer a friend</a>@endif</nav>
    <section class="commerce-access-strip" aria-label="Access summary">
        <div><span>Owned lifetime tests</span><strong>{{ number_format($owned->count()) }}</strong></div>
        <div><span>Unused practice passes</span><strong>{{ number_format($passes->count()) }}</strong></div>
        <div><span>Free store tests</span><strong>{{ number_format($freeTestsCount) }}</strong></div>
        <div><span>Wallet token policy</span><strong>Never expires</strong></div>
    </section>
    <section class="commerce-section" id="your-tests" aria-labelledby="owned-title">
        <div class="commerce-section-heading"><div><h2 id="owned-title">Your tests</h2><p>Open a test to start or continue practice.</p></div>@if($owned->isNotEmpty() || $passes->isNotEmpty())<a href="{{ route('commerce.store') }}#tests">Browse more tests</a>@endif</div>
        <div class="commerce-panel">
            <ul class="commerce-list">
                @forelse($owned as $offer)
                    @php($test = $offer->currentTest())
                    <li><div><strong>{{ $test?->title ?? $offer->test?->title }}</strong><small>Lifetime access · Unlimited retakes</small></div>@if($test)<x-ui.button variant="secondary" :href="route('home.practice', ['test_id' => $test->id])" :aria-label="'Open '.$test->title">Open test</x-ui.button>@endif</li>
                @empty
                    <li><div><strong>No lifetime tests yet</strong><p>{{ $hasPlans ? 'Choose an individual test or receive tests through a monthly plan.' : 'Choose a practice test from the store to unlock unlimited retakes and section practice.' }}</p></div><x-ui.button :href="route('commerce.store')">Explore practice</x-ui.button></li>
                @endforelse
            </ul>
        </div>
        @if($passes->isNotEmpty())
            <h3 class="commerce-subheading">Unused practice passes</h3>
            <div class="commerce-panel">
                <ul class="commerce-list">@foreach($passes as $offer)@php($test = $offer->currentTest())<li><div><strong>{{ $test?->title ?? $offer->test?->title }}</strong><small>One full attempt ready</small></div>@if($test)<x-ui.button variant="secondary" :href="route('home.practice', ['test_id' => $test->id])">Use practice pass</x-ui.button>@endif</li>@endforeach</ul>
            </div>
        @endif
    </section>
    <section class="commerce-section commerce-topup" id="topup" aria-labelledby="topup-title">
        <div>
            <h2 id="topup-title">Top up tokens</h2>
            <p>Choose an amount, then review before paying. Minimum 20,000 VND, in multiples of 10,000 VND.</p>
            <p class="commerce-muted">1 token = 1,000 VND. You can also pay directly for a product without topping up.</p>
            @unless($paymentsEnabled)<div id="topup-unavailable" class="commerce-notice commerce-notice--warning"><p><strong>Online top-ups are not available yet.</strong> Contact the center for token support. <x-commerce.support-links /></p></div>@endunless
        </div>
        <form action="{{ route('commerce.checkout') }}" method="GET" class="commerce-form" data-commerce-topup>
            <input type="hidden" name="_form" value="topup"><input type="hidden" name="kind" value="topup">
            @if(!empty($returnUrl))<input type="hidden" name="return" value="{{ $returnUrl }}">@endif
            <fieldset class="commerce-topup-controls" @disabled(!$paymentsEnabled) @unless($paymentsEnabled) aria-describedby="topup-unavailable" @endunless>
                <fieldset class="commerce-amounts"><legend>Choose a top-up</legend><div class="commerce-amount-buttons">@foreach(\App\Services\CommerceService::TOPUP_SUGGESTIONS as $amount)<button type="button" data-topup-amount="{{ $amount }}" aria-pressed="false">{{ number_format($amount / \App\Services\CommerceService::TOKEN_VALUE_VND) }}k VND</button>@endforeach</div></fieldset>
                <label>Top-up amount (VND)<input type="number" name="amount_vnd" min="{{ \App\Services\CommerceService::TOPUP_MIN_VND }}" max="{{ \App\Services\CommerceService::TOPUP_MAX_VND }}" step="{{ \App\Services\CommerceService::TOPUP_STEP_VND }}" value="{{ $initialTopupVnd }}" required inputmode="numeric" aria-describedby="topup-help"></label>
                <p id="topup-help" class="commerce-topup-preview" role="status" aria-live="polite">You receive <strong data-topup-tokens>{{ number_format((int) ($initialTopupVnd / \App\Services\CommerceService::TOKEN_VALUE_VND)) }}</strong> tokens (<span data-topup-vnd>{{ number_format($initialTopupVnd) }} VND</span>) after payment is confirmed.</p>
            </fieldset>
            @if(!empty($returnUrl))<p class="commerce-muted">You will get a direct link back to finish your purchase after topping up.</p>@endif
            <x-ui.button type="submit" :disabled="!$paymentsEnabled">Review top-up</x-ui.button>
        </form>
    </section>
    @if($showDeliveries)
        <section class="commerce-section" id="deliveries" aria-labelledby="delivery-title"><h2 id="delivery-title">Test delivery schedule</h2><p>Each completed delivery adds two tests to your lifetime collection. Deliveries needing attention remain owed to you.</p>
            <div class="commerce-panel">
                <ul class="commerce-list">@forelse($deliveries as $delivery)<li><div><strong><time datetime="{{ $delivery->due_at }}">{{ \Carbon\Carbon::parse($delivery->due_at)->format('d M Y') }}</time></strong><small>{{ $delivery->quantity }} tests · {{ $delivery->delivered_at ? 'Delivered' : ($delivery->error ? 'Center is preparing replacements' : 'Scheduled') }}</small></div><span class="commerce-status" @if($delivery->delivered_at) data-status="paid" @endif>{{ $delivery->delivered_at ? 'Added to your tests' : 'No action needed' }}</span></li>@empty<li><div>No deliveries scheduled.</div><a href="{{ route('commerce.store') }}#plans">Explore monthly plans</a></li>@endforelse</ul>
            </div>
        </section>
    @endif
    <section class="commerce-section" id="orders" aria-labelledby="orders-title"><h2 id="orders-title">Orders</h2>
        <div class="commerce-panel commerce-panel--table">
            <div class="commerce-table" tabindex="0" role="region" aria-label="Purchase history"><table><thead><tr><th scope="col">Product</th><th scope="col">Amount</th><th scope="col">Status</th><th scope="col">Details</th></tr></thead><tbody>@forelse($orders as $order)<tr><td><strong>{{ $order->snapshot['title'] }}</strong><small>{{ $order->created_at->format('d M Y') }}</small></td><td>{{ $order->method === 'tokens' ? number_format($order->tokens).' tokens' : number_format($order->amount_vnd).' VND' }}</td><td><span class="commerce-status" data-status="{{ $order->status }}">{{ ucfirst($order->status) }}</span></td><td><a href="{{ route('commerce.orders.show', $order->ulid) }}" aria-label="View order for {{ $order->snapshot['title'] }}">View order</a></td></tr>@empty<tr><td colspan="4">No orders yet.</td></tr>@endforelse</tbody></table></div>
        </div>
        {{ $orders->links() }}
    </section>
    <section class="commerce-section" id="token-history" aria-labelledby="history-title"><h2 id="history-title">Token history</h2>
        <div class="commerce-panel commerce-panel--table">
            <div class="commerce-table" tabindex="0" role="region" aria-label="Token transactions"><table><thead><tr><th scope="col">Date</th><th scope="col">Description</th><th scope="col">Change</th><th scope="col">Balance</th></tr></thead><tbody>@forelse($entries as $entry)@php($linkedOrder = $entry->order_id ? ($ordersById[$entry->order_id] ?? null) : null)<tr><td>{{ \Carbon\Carbon::parse($entry->created_at)->format('d M Y H:i') }}</td><td>@if($linkedOrder)<strong>{{ $linkedOrder->snapshot['title'] ?? 'Purchase' }}</strong><small>{{ \App\Models\CommerceOrder::kindLabel($linkedOrder->kind) }} · <a href="{{ route('commerce.orders.show', $linkedOrder->ulid) }}">View order</a></small>@else{{ $entry->reason }}@endif</td><td>{{ $entry->tokens > 0 ? '+' : '' }}{{ number_format($entry->tokens) }}</td><td>{{ number_format($entry->balance_after) }}</td></tr>@empty<tr><td colspan="4">No token transactions yet.</td></tr>@endforelse</tbody></table></div>
        </div>
    </section>
    @if($referralTokens > 0)
        <section class="commerce-section" id="referral" aria-labelledby="referral-title">
            <h2 id="referral-title">Invite a friend, earn {{ number_format($referralTokens) }} tokens</h2>
            <div class="commerce-panel commerce-referral">
                <p>Share DFET SAT with a classmate. After they complete their first paid purchase, message the center with your account email (<code>{{ $user->email }}</code>) and theirs—we will credit <strong>{{ number_format($referralTokens) }} tokens</strong> ({{ number_format($referralTokens * \App\Services\CommerceService::TOKEN_VALUE_VND) }} VND value) to your wallet. <x-commerce.support-links /></p>
            </div>
        </section>
    @endif
</x-commerce.shell>
