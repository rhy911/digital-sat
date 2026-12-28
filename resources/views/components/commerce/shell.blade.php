@props(['title', 'user' => null, 'active' => 'store', 'workspace' => false])
@php($signedIn = $user && !$user->is_guest)
<x-dynamic-component :component="$signedIn ? 'layouts.student' : 'layouts.landing'" :user="$signedIn ? $user : null" :title="$signedIn ? $title : $title . ' — DFET SAT'" :ui="$signedIn ? 'product' : null">
    <div @class(['app-shell app-shell--no-list' => $signedIn, 'product-ui' => !$signedIn])>
        @if ($signedIn)
            <x-shell.icon-rail :logo-href="\App\Support\NavRail::logoHrefForUser($user)" :avatar-label="$user->initials" :items="\App\Support\NavRail::forUser($user, $active)" />
            <main class="shell-content">
        @endif
        <div @class(['commerce-main', 'commerce-main--public' => !$signedIn, 'commerce-main--workspace' => $workspace]) data-commerce-errors="{{ json_encode($errors->getMessages()) }}" data-commerce-old="{{ json_encode(\Illuminate\Support\Arr::except(session()->getOldInput(), ['_token', 'idempotency_key'])) }}">
            <x-ui.flash />
            @if($errors->any())
                @php($errorLinks = session('commerce_error_links', []))
                <div class="commerce-notice commerce-notice--danger" role="alert"><strong>Please check your information.</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@if(is_array($errorLinks) && $errorLinks !== [])<div class="commerce-notice__actions">@foreach($errorLinks as $link)<x-ui.button variant="secondary" size="sm" :href="$link['href']">{{ $link['label'] }} →</x-ui.button>@endforeach</div>@endif</div>
            @endif
            {{ $slot }}
        </div>
        @if ($signedIn)
            </main>
        @endif
    </div>
</x-dynamic-component>
