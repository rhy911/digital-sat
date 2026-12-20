@php($statusTitle = match ($order->status) { 'paid' => 'Payment complete', 'pending' => 'Awaiting payment', 'review' => 'Payment under review', 'failed' => 'Payment not completed', 'refunded' => 'Refund recorded', default => 'Order status' })
<x-commerce.shell title="Order status" :user="$user" :active="$user->role === 'admin' ? 'commerce' : 'wallet'">
    <a class="commerce-back" href="{{ $user->role === 'admin' ? route('commerce.admin', ['section' => 'orders', 'period' => 'all']) : route('commerce.wallet').'#orders' }}">{{ $user->role === 'admin' ? 'Back to commerce orders' : 'Back to your orders' }}</a>
    <header class="commerce-heading"><div><h1>{{ $order->snapshot['title'] }}</h1><p>{{ \App\Models\CommerceOrder::kindLabel($order->kind) }}</p></div></header>
    <section class="commerce-order" data-commerce-order-url="{{ route('commerce.orders.show', $order->ulid) }}" data-commerce-order-status="{{ $order->status }}" aria-labelledby="order-status-title">
        <div class="commerce-order-heading"><h2 id="order-status-title">{{ $statusTitle }}</h2><span class="commerce-status" data-status="{{ $order->status }}">{{ ucfirst($order->status) }}</span></div>
        <p data-order-live role="status" aria-live="polite">{{ $user->role === 'admin' ? ($order->fulfilled_at ? 'This purchase has been fulfilled for account '.$order->user_id.'.' : 'This purchase is awaiting fulfillment for account '.$order->user_id.'.') : ($order->fulfilled_at ? 'Your purchase has been added to your account.' : 'Your purchase will be available after payment is confirmed.') }}</p>
        <dl class="commerce-summary-list"><div><dt>Order reference</dt><dd class="commerce-reference">{{ $order->ulid }}</dd></div><div><dt>Payment</dt><dd>{{ $order->method === 'tokens' ? number_format($order->tokens).' tokens' : number_format($order->amount_vnd).' VND' }}</dd></div><div><dt>Date</dt><dd>{{ $order->created_at->format('d M Y, H:i') }}</dd></div></dl>
        @if($order->status === 'pending')
            <p>Waiting for confirmation. You can check again without starting another payment.</p>
            @if($order->checkout_url)<x-ui.button :href="$order->checkout_url">Open secure payment</x-ui.button>@else<p>Your payment link is being prepared. Check the status again shortly.</p>@endif
            <form method="POST" action="{{ route('commerce.orders.check', $order->ulid) }}" class="commerce-check-status"><input type="hidden" name="_form" value="check-{{ $order->id }}">@csrf<x-ui.button type="submit" variant="secondary">Check payment status</x-ui.button></form>
        @elseif($order->status === 'review')<p>The center is reviewing this payment. Keep your order reference and contact the center. Please do not pay again. <x-commerce.support-links /></p>
        @elseif($order->status === 'failed')<p>This checkout has expired or was cancelled. If money left your account, contact the center with this order reference before placing another order. <x-commerce.support-links /></p>
        @elseif($order->status === 'refunded')<p>The center recorded a manual refund. Contact the center for bank refund details. <x-commerce.support-links /></p>@endif
        @if($order->kind === 'plan' && $order->fulfilled_at && isset($deliveredTests) && $deliveredTests->isNotEmpty())
            <section class="commerce-order-unlocked" aria-labelledby="unlocked-tests-title">
                <h3 id="unlocked-tests-title">Unlocked right now</h3>
                <ul class="commerce-list">
                    @foreach($deliveredTests as $deliveredTest)
                        <li>
                            <div><strong>{{ $deliveredTest->title }}</strong><small>Lifetime access · Unlimited retakes</small></div>
                            <x-ui.button :href="route('home.practice', ['test_id' => $deliveredTest->id])" variant="secondary" size="sm">Start test</x-ui.button>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
        <div class="commerce-actions">
            @if($order->fulfilled_at && $order->kind === 'topup' && !empty($order->snapshot['return_url']))
                <x-ui.button :href="$order->snapshot['return_url']">Continue to your purchase</x-ui.button>
            @elseif($order->fulfilled_at && $order->kind !== 'topup' && ($order->kind !== 'plan' || empty($deliveredTests) || $deliveredTests->isEmpty()))
                <x-ui.button :href="$test ? route('home.practice', ['test_id' => $test->id]) : route('home.practice')">{{ $test ? 'Open this test' : 'Open test library' }}</x-ui.button>
            @endif
            <x-ui.button :href="$user->role === 'admin' ? route('commerce.admin', ['section' => 'orders', 'period' => 'all']) : route('commerce.wallet')" variant="secondary">{{ $user->role === 'admin' ? 'View commerce orders' : 'View wallet and purchases' }}</x-ui.button>
        </div>
        @if($user->role === 'admin' && !$order->fulfilled_at && in_array($order->status, ['pending', 'failed', 'review']))
            <section class="commerce-section" aria-labelledby="resolve-order-title">
                <h2 id="resolve-order-title">Resolve this order</h2>
                <p>Account {{ $order->user_id }}. Verify the payment before granting access. Recording a refund does not transfer bank funds.</p>
                <form method="POST" action="{{ route('commerce.orders.resolve', $order->ulid) }}" class="commerce-form">
                    <input type="hidden" name="_form" value="resolve-{{ $order->id }}">@csrf
                    <label>Action<select name="action"><option value="retry">Retry verified reconciliation</option><option value="refunded">Record manual bank refund</option></select></label>
                    <label>Reason<input name="reason" required maxlength="500"></label>
                    <x-ui.button type="submit" variant="secondary">Record resolution</x-ui.button>
                </form>
            </section>
        @endif
    </section>
</x-commerce.shell>
