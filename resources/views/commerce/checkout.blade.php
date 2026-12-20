@php
    $isTopup = $kind === 'topup';
    $canUseTokens = !$isTopup && $user->token_balance >= $tokens;
    $canPayDirectly = (bool) config('commerce.payments_enabled');
    $defaultMethod = $isTopup
        ? ($canPayDirectly ? 'payos' : '')
        : ($canUseTokens ? 'tokens' : ($canPayDirectly ? 'payos' : ''));
    $selectedMethod = match (old('method')) {
        'tokens' => $canUseTokens ? 'tokens' : $defaultMethod,
        'payos' => $canPayDirectly ? 'payos' : $defaultMethod,
        default => $defaultMethod,
    };
    $accessLabel = \App\Models\CommerceOrder::kindLabel($kind);
    $shortfall = max(0, $tokens - $user->token_balance);
    $prefillTokens = max(intdiv(\App\Services\CommerceService::TOPUP_MIN_VND, \App\Services\CommerceService::TOKEN_VALUE_VND), (int) (ceil($shortfall / 10) * 10));
    $prefillVnd = $prefillTokens * \App\Services\CommerceService::TOKEN_VALUE_VND;
    $topupHref = route('commerce.wallet', ['amount_vnd' => $prefillVnd, 'return' => request()->getRequestUri()]) . '#topup';
@endphp
<x-commerce.shell title="Review your purchase" :user="$user">
    <a class="commerce-back" href="{{ $isTopup ? route('commerce.wallet').'#topup' : route('commerce.store').($offer ? '#offer-'.$offer->id : ($kind === 'plan' ? '#plans' : '#tests')) }}">Back to {{ $isTopup ? 'wallet' : 'store' }}</a>
    <header class="commerce-heading">
        <div><h1>Review your purchase</h1><p>Check your access and payment method. Nothing is charged until you confirm.</p></div>
    </header>
    <div class="commerce-checkout" x-data="{ method: @js($selectedMethod) }">
        <section aria-labelledby="purchase-title">
            <h2 id="purchase-title">{{ $snapshot['title'] }}</h2>
            <p class="commerce-status">{{ $accessLabel }}</p>
            @if($kind === 'lifetime')
                <ul class="commerce-benefits"><li>Keep this test permanently.</li><li>Unlimited full-test retakes and individual section practice.</li><li>Answers, worked explanations and score reports included.</li></ul>
                @if($snapshot['upgrade_discount_percent'])<p>Your {{ $snapshot['upgrade_discount_percent'] }}% paid-attempt upgrade discount is included. The price is rounded up to a whole token.</p>@endif
                @if($hasUnusedPass)<div class="commerce-notice commerce-notice--warning"><p>Your unused pass stays on your account. Contact the center about a refund before upgrading if needed. <x-commerce.support-links /></p></div>@endif
            @elseif($kind === 'attempt')
                <ul class="commerce-benefits"><li>One full test attempt, with answers, explanations and its report.</li><li>Continue the same attempt without another charge.</li><li>A new attempt needs another pass. Individual section practice requires lifetime access.</li></ul>
            @elseif($kind === 'plan')
                <ul class="commerce-benefits"><li>{{ $snapshot['months'] * $snapshot['quantity'] }} tests across {{ $snapshot['months'] }} releases.</li><li>{{ $snapshot['quantity'] }} tests now, then {{ $snapshot['quantity'] }} on each monthly anniversary.</li><li>The center selects each release and replaces tests you already own.</li><li>Keep every delivered test permanently. Pay once, with no automatic renewal.</li></ul>
            @else
                <p>Add {{ number_format($tokens) }} tokens after payment is confirmed. Your tokens do not expire.</p>
            @endif
        </section>
        <aside class="commerce-summary" aria-labelledby="summary-title">
            <h2 id="summary-title">Purchase summary</h2>
            <dl class="commerce-summary-list"><div><dt>{{ $accessLabel }}</dt><dd>{{ $snapshot['title'] }}</dd></div></dl>
            <p class="commerce-price"><strong>{{ number_format($tokens) }} <span>tokens</span></strong><small>{{ number_format($tokens * \App\Services\CommerceService::TOKEN_VALUE_VND) }} VND</small></p>
            <dl class="commerce-summary-list">
                <div><dt>Current balance</dt><dd>{{ number_format($user->token_balance) }} tokens</dd></div>
                @unless($isTopup)
                    <div x-show="method === 'tokens' && {{ $canUseTokens ? 'true' : 'false' }}" @if($selectedMethod !== 'tokens') x-cloak @endif><dt>Balance after purchase</dt><dd>{{ number_format(max(0, $user->token_balance - $tokens)) }} tokens</dd></div>
                    <div x-show="method !== 'tokens'" @if($selectedMethod === 'tokens') x-cloak @endif><dt>Balance after purchase</dt><dd>{{ number_format($user->token_balance) }} tokens</dd></div>
                @else
                    <div><dt>After confirmed payment</dt><dd>{{ number_format($user->token_balance + $tokens) }} tokens</dd></div>
                @endunless
            </dl>
            <p class="commerce-muted">1 token = 1,000 VND</p>
        </aside>
        <form method="POST" action="{{ route('commerce.purchase') }}" class="commerce-form" data-commerce-submit>
            @csrf
            <input type="hidden" name="_form" value="checkout">
            <input type="hidden" name="kind" value="{{ $kind }}">
            <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
            <input type="hidden" name="quoted_tokens" value="{{ $tokens }}">
            @if($offer)<input type="hidden" name="offer_id" value="{{ $offer->id }}">@endif
            @if($plan)<input type="hidden" name="plan_id" value="{{ $plan->id }}">@endif
            @if($isTopup)<input type="hidden" name="amount_vnd" value="{{ $tokens * \App\Services\CommerceService::TOKEN_VALUE_VND }}">@endif
            @if($isTopup && !empty($returnUrl))<input type="hidden" name="return" value="{{ $returnUrl }}">@endif
            <fieldset class="commerce-payment-methods">
                <legend>Payment method</legend>
                @unless($isTopup)
                    <label class="commerce-payment-option">
                        <input type="radio" name="method" value="tokens" x-model="method" @checked($selectedMethod === 'tokens') @disabled(!$canUseTokens) required>
                        <span><strong>Use tokens</strong><small>{{ number_format($user->token_balance) }} tokens available</small></span>
                    </label>
                    @unless($canUseTokens)
                        @if($canPayDirectly)
                            <p class="commerce-muted commerce-inline-note">Short {{ number_format($shortfall) }} tokens for wallet payment. <a href="{{ $topupHref }}">Top up {{ number_format($prefillTokens) }} tokens</a> or pay directly below.</p>
                        @else
                            <div class="commerce-notice commerce-notice--warning"><p>You need {{ number_format($shortfall) }} more tokens. Online top-ups are not available yet. Contact the center for token support. <x-commerce.support-links /></p></div>
                        @endif
                    @endunless
                @endunless
                <label class="commerce-payment-option">
                    <input type="radio" name="method" value="payos" x-model="method" @checked($selectedMethod === 'payos') @disabled(!$canPayDirectly) required>
                    <span><strong>Pay directly via VietQR / Bank transfer</strong><small>{{ number_format($tokens * \App\Services\CommerceService::TOKEN_VALUE_VND) }} VND via payOS · instant unlock · {{ $isTopup ? 'credits your wallet' : 'keeps your token balance unchanged' }}</small></span>
                </label>
                @unless($canPayDirectly)<p class="commerce-muted">Direct payments are not available yet.</p>@endunless
            </fieldset>
            <x-ui.button type="submit" :disabled="!$canUseTokens && !$canPayDirectly">
                <span x-show="method === 'tokens'" @if($selectedMethod !== 'tokens') x-cloak @endif>Confirm purchase · {{ number_format($tokens) }} tokens</span>
                <span x-show="method !== 'tokens'" @if($selectedMethod === 'tokens') x-cloak @endif>Continue to secure payment</span>
            </x-ui.button>
        </form>
    </div>
</x-commerce.shell>
