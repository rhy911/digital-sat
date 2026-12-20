@props(['kind', 'tokens', 'offer' => null, 'plan' => null, 'label' => 'Review purchase', 'variant' => 'primary'])
<div class="commerce-buy">
    <p class="commerce-price"><strong>{{ number_format($tokens) }} <span>tokens</span></strong><small>{{ number_format($tokens * \App\Services\CommerceService::TOKEN_VALUE_VND) }} VND</small></p>
    <x-ui.button :href="route('commerce.checkout', array_filter(['kind' => $kind, 'offer_id' => $offer?->id, 'plan_id' => $plan?->id]))" :variant="$variant">{{ $label }}</x-ui.button>
</div>
