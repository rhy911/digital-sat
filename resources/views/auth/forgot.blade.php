<x-layouts.auth title="Forgot Password">
    @push('scripts')
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                const authForm = new AuthForm('forgotForm', {
                    onSuccess: (data) => {
                        authForm.showSuccess(data.message || 'Password reset link sent! Check your email.');
                        const forgotForm = document.getElementById('forgotForm');
                        if (forgotForm) forgotForm.reset();
                    }
                });
            });
        </script>
    @endpush

    <!-- Back -->
    <x-auth.back-link />

    <!-- Title -->
    <div class="flex flex-col justify-center items-center gap-1">
        <h1 class="text-2xl sm:text-3xl font-bold text-center m-0 text-slate-900">Forgot Your Password?</h1>
        <p class="text-sm sm:text-base text-gray-600 text-center">We'll help you get back on track.</p>
    </div>

    <!-- Form -->
    <form id="forgotForm" action="{{ route('forgot') }}" method="POST" novalidate class="w-full">
        @csrf
        <div class="auth-form-group">
            <label for="email" class="form-label">Email Address</label>
        <input type="email" class="form-control" id="email" name="email" autocomplete="email"
                value="{{ old('email') }}" maxlength="255" required aria-describedby="email-error"
                @error('email') aria-invalid="true" @enderror>
            <div class="invalid-feedback" id="email-error">@error('email'){{ $message }}@enderror</div>
        </div>

        <x-auth.alerts :show-success="true" :inline-fields="['email']" />

        <button type="submit" id="submitBtn" class="submit-btn" data-processing-text="Sending...">Send reset
            link</button>
    </form>

    <!-- Help -->
    <div class="links text-center">
        <a href="{{ route('signin') }}" class="text-sm font-semibold">Back to sign in</a>
    </div>
</x-layouts.auth>
