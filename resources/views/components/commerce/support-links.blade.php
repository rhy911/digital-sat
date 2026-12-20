@php($channels = \App\Services\CommerceService::supportChannels())
@if($channels !== [])
    <span class="commerce-support-links">
        @foreach($channels as $channel)
            <a href="{{ $channel['href'] }}" @if($channel['external']) target="_blank" rel="noopener noreferrer" @endif>{{ $channel['shortLabel'] }}</a>
        @endforeach
    </span>
@endif
