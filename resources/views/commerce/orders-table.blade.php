<div class="commerce-table" tabindex="0" role="region" aria-label="Commerce orders">
    <table><thead><tr><th scope="col">Customer / reference</th><th scope="col">Product</th><th scope="col">Payment</th><th scope="col">Status / date</th><th scope="col">Action</th></tr></thead>
        <tbody>@forelse($orders as $order)<tr id="admin-order-{{ $order->id }}">
            <td><strong>{{ $order->user?->name ?? 'Account '.$order->user_id }}</strong><small>{{ $order->user?->email }}</small><small class="commerce-reference">{{ $order->ulid }}</small></td>
            <td><strong>{{ $order->snapshot['title'] }}</strong><small>{{ \App\Models\CommerceOrder::kindLabel($order->kind) }}</small></td>
            <td><strong>{{ $order->method === 'tokens' ? number_format($order->tokens).' tokens' : number_format($order->amount_vnd).' VND' }}</strong><small>{{ $order->method === 'tokens' ? 'Wallet' : 'payOS' }}</small></td>
            <td><span class="commerce-status" data-status="{{ $order->status }}">{{ ucfirst($order->status) }}</span><small>Created {{ $order->created_at->format('d M Y, H:i') }}</small>@if($order->fulfilled_at)<small>Completed {{ $order->fulfilled_at->format('d M Y, H:i') }}</small>@endif</td>
            <td><a href="{{ route('commerce.orders.show', $order->ulid) }}">{{ $order->status === 'review' ? 'Review order' : 'View order' }}</a></td>
        </tr>@empty<tr><td colspan="5">No orders match these filters. Try another date range or clear the filters.</td></tr>@endforelse</tbody>
    </table>
</div>
