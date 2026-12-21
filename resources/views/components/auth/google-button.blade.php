@if (\App\Http\Controllers\Auth\GoogleAuthController::isConfigured())
    <div {{ $attributes->class('flex flex-col gap-4 w-full') }}>
        <a href="{{ route('auth.google') }}" class="secondary-btn w-full gap-2.5">
            <x-auth.google-icon />
            <span>Continue with Google</span>
        </a>
        <div class="auth-divider">
            <span>or continue with email</span>
        </div>
    </div>
@endif
