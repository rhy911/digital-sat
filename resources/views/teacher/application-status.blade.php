<x-layouts.auth title="Teacher account review">
    <div class="auth-heading">
        <h1>Teacher account review</h1>
        @if ($user->teacher_approval_status === 'rejected')
            <p>Your request for educator access was not approved.</p>
        @else
            <p>Your email is verified and your application is in the review queue.</p>
        @endif
    </div>

    <p class="auth-account-email">{{ $user->email }}</p>

    @if ($user->teacher_approval_status === 'rejected')
        <div class="auth-notice auth-notice--error" role="status">
            <x-ui.icon name="exclamation-circle-fill" class="auth-notice__icon w-[1.125rem] h-[1.125rem]" />
            <div class="min-w-0 space-y-1">
                <span class="auth-notice__title">Application not approved</span>
                <p>{{ $user->teacher_rejection_reason ?: 'Please contact our support team for details on your application.' }}</p>
                <p>Questions or updated credentials? Email <a href="mailto:support@digisat.org" class="underline font-semibold">support@digisat.org</a>.</p>
            </div>
        </div>
    @else
        <div class="auth-notice auth-notice--info" role="status">
            <x-ui.icon name="info-circle" class="auth-notice__icon w-[1.125rem] h-[1.125rem]" />
            <div class="min-w-0 space-y-1">
                <span class="auth-notice__title">Status: Pending review</span>
                <p>Your email is verified. An administrator still needs to approve teacher access before you can create classes or tests.</p>
            </div>
        </div>
    @endif

    <form id="app-status-logout-form" action="{{ route('logout') }}" method="POST" class="w-full">
        @csrf
        <button type="submit" class="secondary-btn w-full">Sign out</button>
    </form>

    @push('scripts')
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                const logoutForm = document.getElementById('app-status-logout-form');
                if (typeof window.initAjaxLogout === 'function') {
                    window.initAjaxLogout({ formEl: logoutForm, redirectTo: '/signin' });
                }
            });
        </script>
    @endpush
</x-layouts.auth>
