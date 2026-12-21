@php
    $items = \App\Console\Commands\QueueHealthCommand::healthStrip();
    $icons = ['ok' => 'check-circle', 'warning' => 'alert-triangle', 'danger' => 'exclamation-circle-fill'];
    $srLabels = ['ok' => 'Healthy', 'warning' => 'Warning', 'danger' => 'Critical'];
@endphp
<div class="admin-health-strip" role="region" aria-label="System health">
    @foreach($items as $item)
        @php
            $tag = $item['href'] ? 'a' : 'span';
            $level = $item['level'];
        @endphp
        <{{ $tag }} @if($item['href']) href="{{ $item['href'] }}" @endif class="admin-health-pill" data-level="{{ $level }}">
            <x-ui.icon :name="$icons[$level]" class="w-3.5 h-3.5 shrink-0" aria-hidden="true" />
            <span class="sr-only">{{ $srLabels[$level] }}:</span>
            <span>{{ $item['label'] }}</span>
            <strong>{{ $item['value'] }}</strong>
        </{{ $tag }}>
    @endforeach
</div>
