@php
    $metrics = [
        ['label' => 'Completed online payments', 'value' => $current['payments'], 'previous' => $previous['payments'], 'unit' => 'VND', 'query' => ['section' => 'orders', 'basis' => 'completed', 'status' => 'paid', 'method' => 'payos']],
        ['label' => 'Completed product purchases', 'value' => $current['purchases'], 'previous' => $previous['purchases'], 'unit' => '', 'query' => ['section' => 'orders', 'basis' => 'completed', 'status' => 'paid', 'kind' => 'product']],
        ['label' => 'Active plans', 'value' => $activePlans, 'unit' => '', 'query' => ['section' => 'plans', 'enrollment' => 'active']],
        ['label' => 'New tutor requests', 'value' => $current['leads'], 'previous' => $previous['leads'], 'unit' => '', 'query' => ['section' => 'tutors']],
    ];
    $trendMaximum = max(1, max(array_column($trend, 'value')));
@endphp
<section aria-labelledby="performance-title">
    <div class="commerce-section-heading"><div><h2 id="performance-title">Business overview</h2><p class="commerce-muted">{{ $from->format('d M Y') }}–{{ $until->copy()->subDay()->format('d M Y') }} · Compared with {{ $previousFrom->format('d M') }}–{{ $from->copy()->subDay()->format('d M Y') }}</p></div></div>
    <dl class="commerce-metrics">
        @foreach($metrics as $metric)
            <div><dt><a href="{{ route('commerce.admin', $metric['query'] + $reportQuery) }}">{{ $metric['label'] }}</a></dt><dd>{{ number_format($metric['value']) }} @if($metric['unit'])<span>{{ $metric['unit'] }}</span>@endif</dd>
                <dd class="commerce-metric-context">@if(!array_key_exists('previous', $metric))Current snapshot · all dates
                    @elseif($metric['previous'] > 0){{ number_format(abs(($metric['value'] - $metric['previous']) / $metric['previous'] * 100), 1) }}% {{ $metric['value'] >= $metric['previous'] ? 'up' : 'down' }} from {{ number_format($metric['previous']) }}
                    @elseif($metric['value'] > 0)No activity in the previous period
                    @else No change · zero in both periods @endif</dd>
            </div>
        @endforeach
    </dl>
    <p class="commerce-muted">Online payments include wallet top-ups and direct purchases completed through payOS. Product purchases exclude top-ups. These are separate measures; token spending is not additional cash received.</p>
</section>
<div class="commerce-dashboard-grid">
    <section class="commerce-chart-panel" aria-labelledby="payments-trend-title">
        <div class="commerce-section-heading"><div><h2 id="payments-trend-title">Online payment activity</h2><p class="commerce-muted">Completed value in VND · {{ match($bucket) { 'day' => 'Daily', 'week' => 'Weekly', default => 'Monthly' } }} totals · Select a bar to inspect orders</p></div><strong>{{ number_format($current['payments']) }} VND</strong></div>
        @if($current['payments'] > 0)
            <figure aria-labelledby="payments-trend-title">
                <div class="commerce-chart" style="--columns: {{ count($trend) }}">
                    @foreach($trend as $point)
                        <a href="{{ route('commerce.admin', ['section' => 'orders', 'basis' => 'completed', 'status' => 'paid', 'method' => 'payos', 'period' => 'custom', 'from' => $point['from'], 'to' => $point['to']]) }}" aria-label="{{ $point['from'] }} to {{ $point['to'] }}: {{ number_format($point['value']) }} VND" title="{{ $point['from'] }}–{{ $point['to'] }}: {{ number_format($point['value']) }} VND" style="--bar: {{ round($point['value'] / $trendMaximum * 100, 2) }}%"><span aria-hidden="true"></span></a>
                    @endforeach
                </div>
                <figcaption class="commerce-chart-axis"><span>{{ $from->format('d M') }}</span><span>{{ number_format($trendMaximum) }} VND peak</span><span>{{ $until->copy()->subDay()->format('d M') }}</span></figcaption>
            </figure>
        @else
            <div class="commerce-chart-empty"><strong>No completed online payments in this period.</strong><p>Wallet-funded purchases can still appear in completed product purchases.</p><a href="{{ route('commerce.admin', ['section' => 'orders', 'period' => 'all', 'status' => 'pending', 'method' => 'payos']) }}">Check pending payments</a></div>
        @endif
        <details><summary>View payment totals as a table</summary><div class="commerce-table" tabindex="0" role="region" aria-label="Payment activity data"><table><thead><tr><th scope="col">Period</th><th scope="col">Completed value (VND)</th></tr></thead><tbody>@foreach($trend as $point)<tr><td>{{ $point['from'] }}@if($point['from'] !== $point['to'])–{{ $point['to'] }}@endif</td><td>{{ number_format($point['value']) }}</td></tr>@endforeach</tbody></table></div></details>
        <p class="commerce-muted">Dates use completion time in {{ config('app.timezone') }}. This is checkout value, before any separately handled bank fees or refunds.</p>
    </section>
    <section class="commerce-token-summary" aria-labelledby="token-activity-title">
        <h2 id="token-activity-title">Token activity</h2><p class="commerce-muted">In the selected period</p>
        <dl class="commerce-summary-list"><div><dt>Top-ups credited</dt><dd>{{ number_format($current['topups']) }} tokens</dd></div><div><dt>Spent on purchases</dt><dd>{{ number_format($current['spent']) }} tokens</dd></div></dl>
        <a href="{{ route('commerce.admin', ['section' => 'tokens'] + $reportQuery) }}">Inspect token ledger</a>
        <p class="commerce-muted">Manual corrections appear in the ledger and are excluded from top-ups and purchase spending.</p>
    </section>
</div>
<section class="commerce-section" aria-labelledby="review-queue-title">
    <div class="commerce-section-heading"><div><h2 id="review-queue-title">Payment review queue</h2><p class="commerce-muted">Oldest unresolved orders first · all dates</p></div><a href="{{ route('commerce.admin', ['section' => 'orders', 'period' => 'all', 'status' => 'review']) }}">View all {{ number_format($attention['review']) }}</a></div>
    <ul class="commerce-list">@forelse($reviewOrders as $order)<li><div><strong>{{ $order->user?->name ?? 'Account '.$order->user_id }}</strong><small>{{ $order->snapshot['title'] }} · {{ $order->created_at->format('d M Y') }}</small><p>{{ $order->review_reason }}</p></div><a href="{{ route('commerce.orders.show', $order->ulid) }}">Review order</a></li>@empty<li>No payments need review. New issues will appear here.</li>@endforelse</ul>
</section>
<section class="commerce-section" aria-labelledby="recent-orders-title">
    <div class="commerce-section-heading"><div><h2 id="recent-orders-title">Recent orders</h2><p class="commerce-muted">Latest five orders · all dates and statuses</p></div><a href="{{ route('commerce.admin', ['section' => 'orders', 'period' => 'all']) }}">View all orders</a></div>
    @include('commerce.orders-table', ['orders' => $recentOrders])
</section>
