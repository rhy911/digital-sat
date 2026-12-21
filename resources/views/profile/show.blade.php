<x-layouts.student :user="$user" title="My Profile">
    @push('styles')
        @vite(['resources/css/student/profile.css'])
    @endpush

    @php
        $hasPrivacyTab = $user->role === 'student';
        $tabs = [
            'account' => [
                'label' => 'Profile details',
                'icon' => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8z" stroke-linecap="round" stroke-linejoin="round" />',
            ],
            'security' => [
                'label' => 'Sign-in & password',
                'icon' => '<rect x="3" y="11" width="18" height="11" rx="2" ry="2" /><path d="M7 11V7a5 5 0 0 1 10 0v4" stroke-linecap="round" stroke-linejoin="round" />',
            ],
        ];
        if ($hasPrivacyTab) {
            $tabs['privacy'] = [
                'label' => 'Privacy',
                'icon' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z" stroke-linecap="round" stroke-linejoin="round" />',
            ];
        }
        $allowedTabs = array_keys($tabs);
        $forcedTab = $errors->hasAny(['current_password', 'password', 'password_confirmation'])
            ? 'security'
            : ($errors->hasAny(['name', 'username', 'email']) ? 'account' : null);
        $passwordFields = [
            ['id' => 'current_password', 'label' => 'Current password', 'autocomplete' => 'current-password', 'full' => true],
            ['id' => 'password', 'label' => 'New password', 'autocomplete' => 'new-password', 'full' => false],
            ['id' => 'password_confirmation', 'label' => 'Confirm password', 'autocomplete' => 'new-password', 'full' => false],
        ];
    @endphp

    <div class="app-shell app-shell--no-list">
        <x-shell.icon-rail :logo-href="\App\Support\NavRail::logoHrefForUser($user)" :avatar-label="$user->initials"
            :items="\App\Support\NavRail::forUser($user)" />

        <main class="shell-content">
            <div class="profile-settings"
                x-data="{
                    tabs: @js($allowedTabs),
                    forced: @js($forcedTab),
                    horizontal: window.matchMedia('(max-width: 768px)').matches,
                    tab: @js($forcedTab ?? 'account'),
                    init() {
                        const mq = window.matchMedia('(max-width: 768px)');
                        mq.addEventListener('change', (e) => { this.horizontal = e.matches; });
                        if (!this.forced) {
                            const saved = sessionStorage.getItem('profileActiveTab');
                            if (this.tabs.includes(saved)) this.tab = saved;
                        }
                    },
                    go(next) {
                        this.tab = next;
                        this.$nextTick(() => document.getElementById('ps-tab-' + next)?.focus());
                    }
                }"
                x-effect="sessionStorage.setItem('profileActiveTab', tab)">

                <header class="page-header mb-6">
                    <h1>Profile &amp; settings</h1>
                    <p>Manage your account details, sign-in security, and sharing preferences.</p>
                </header>

                <div class="profile-settings__grid">
                    {{-- Sidebar: identity card + tab nav --}}
                    <div class="profile-settings__sidebar">
                        <div class="ui-card ps-id-card border">
                            <div class="ps-id-card__avatar" aria-hidden="true">{{ $user->initials }}</div>
                            <h2 class="ps-id-card__name">{{ $user->name ?: $user->username }}</h2>
                            <div class="ps-id-card__handle">{{ '@' . $user->username }}</div>
                            <span class="ps-role-pill">{{ ucfirst($user->role) }}</span>
                        </div>

                        <div class="ui-card ps-tab-nav border" role="tablist" aria-label="Profile sections"
                            :aria-orientation="horizontal ? 'horizontal' : 'vertical'"
                            @keydown.arrow-down.prevent="go(tabs[(tabs.indexOf(tab) + 1) % tabs.length])"
                            @keydown.arrow-right.prevent="go(tabs[(tabs.indexOf(tab) + 1) % tabs.length])"
                            @keydown.arrow-up.prevent="go(tabs[(tabs.indexOf(tab) - 1 + tabs.length) % tabs.length])"
                            @keydown.arrow-left.prevent="go(tabs[(tabs.indexOf(tab) - 1 + tabs.length) % tabs.length])"
                            @keydown.home.prevent="go(tabs[0])"
                            @keydown.end.prevent="go(tabs[tabs.length - 1])">
                            @foreach ($tabs as $key => $meta)
                                <button type="button" role="tab" id="ps-tab-{{ $key }}" aria-controls="ps-panel-{{ $key }}"
                                    class="ps-tab" :class="{ 'is-active': tab === '{{ $key }}' }"
                                    :aria-selected="tab === '{{ $key }}' ? 'true' : 'false'"
                                    :tabindex="tab === '{{ $key }}' ? 0 : -1"
                                    @click="tab = '{{ $key }}'">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">{!! $meta['icon'] !!}</svg>
                                    {{ $meta['label'] }}
                                </button>
                            @endforeach
                        </div>
                    </div>

                    {{-- Content --}}
                    <div class="min-w-0">
                        @if (session('success'))
                            <x-ui.alert type="success" class="mb-5">{{ session('success') }}</x-ui.alert>
                        @endif

                        @if ($errors->any())
                            <x-ui.alert type="danger" :messages="$errors->all()" class="mb-5" />
                        @endif

                        {{-- Profile details --}}
                        <section class="ui-card ps-panel border" role="tabpanel" id="ps-panel-account" aria-labelledby="ps-tab-account"
                            tabindex="0" x-show="tab === 'account'" x-cloak>
                            <h2 class="ps-panel__title">Profile details</h2>
                            <p class="ps-panel__desc">Update the name and username other people on the platform see.</p>

                            <form method="POST" action="{{ route('profile.update') }}">
                                @csrf
                                <div class="ps-grid-2">
                                    <div class="ps-field">
                                        <label for="name">Name</label>
                                        <input type="text" id="name" name="name" value="{{ old('name', $user->name) }}"
                                            required autocomplete="name"
                                            aria-describedby="name-hint{{ $errors->has('name') ? ' name-error' : '' }}"
                                            @error('name') aria-invalid="true" @enderror>
                                        <span id="name-hint" class="ps-field__hint">Visible to classmates and teachers.</span>
                                        @error('name')
                                            <p id="name-error" class="ps-field__error" role="alert">{{ $message }}</p>
                                        @enderror
                                    </div>
                                    <div class="ps-field">
                                        <label for="username">Username</label>
                                        <input type="text" id="username" name="username"
                                            value="{{ old('username', $user->username) }}" required autocomplete="username"
                                            aria-describedby="username-hint{{ $errors->has('username') ? ' username-error' : '' }}"
                                            @error('username') aria-invalid="true" @enderror>
                                        <span id="username-hint" class="ps-field__hint">Your unique handle on the platform.</span>
                                        @error('username')
                                            <p id="username-error" class="ps-field__error" role="alert">{{ $message }}</p>
                                        @enderror
                                    </div>
                                    <div class="ps-field ps-field--full">
                                        <label for="email">Email address <span class="ps-readonly-tag">Read-only</span></label>
                                        <div class="ps-lock">
                                            <input type="email" id="email" name="email" value="{{ $user->email }}" readonly
                                                aria-describedby="email-hint{{ $errors->has('email') ? ' email-error' : '' }}"
                                                @error('email') aria-invalid="true" @enderror>
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"
                                                stroke="currentColor" stroke-width="2" aria-hidden="true">
                                                <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                                                <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                                            </svg>
                                        </div>
                                        <span id="email-hint" class="ps-field__hint">Contact support to change your email address.</span>
                                        @error('email')
                                            <p id="email-error" class="ps-field__error" role="alert">{{ $message }}</p>
                                        @enderror
                                    </div>
                                </div>
                                <div class="ps-footer">
                                    <x-ui.button type="submit" variant="primary">Save profile</x-ui.button>
                                </div>
                            </form>
                        </section>

                        {{-- Sign-in & password --}}
                        <section class="ui-card ps-panel border" role="tabpanel" id="ps-panel-security" aria-labelledby="ps-tab-security"
                            tabindex="0" x-show="tab === 'security'" x-cloak>
                            <h2 class="ps-panel__title">Sign-in &amp; password</h2>
                            <p class="ps-panel__desc">Use a long, random password to keep your account secure.</p>

                            @if ($user->google_id)
                                <p class="mb-5 rounded-[10px] border border-[var(--ds-brand-line)] bg-brand-soft px-4 py-3 text-sm leading-normal text-[var(--ds-text-primary)]">
                                    Google sign-in is connected. Created your account with Google? Sign out and use <strong>Forgot password</strong> to set a local password.
                                </p>
                            @endif

                            <form method="POST" action="{{ route('profile.update') }}">
                                @csrf
                                <input type="hidden" name="name" value="{{ $user->name }}">
                                <input type="hidden" name="username" value="{{ $user->username }}">
                                <input type="hidden" name="email" value="{{ $user->email }}">

                                <div class="ps-grid-2">
                                    @foreach ($passwordFields as $field)
                                        <div class="ps-field {{ $field['full'] ? 'ps-field--full' : '' }}" x-data="{ show: false }">
                                            <label for="{{ $field['id'] }}">{{ $field['label'] }}</label>
                                            <div class="ps-password">
                                                <input :type="show ? 'text' : 'password'" id="{{ $field['id'] }}"
                                                    name="{{ $field['id'] }}" required autocomplete="{{ $field['autocomplete'] }}"
                                                    @error($field['id']) aria-invalid="true" aria-describedby="{{ $field['id'] }}-error" @enderror>
                                                <button type="button" class="ps-password-toggle" @click="show = !show"
                                                    :aria-label="show ? 'Hide password' : 'Show password'">
                                                    <x-ui.icon name="eye" class="w-[1.125rem] h-[1.125rem]" />
                                                </button>
                                            </div>
                                            @error($field['id'])
                                                <p id="{{ $field['id'] }}-error" class="ps-field__error" role="alert">{{ $message }}</p>
                                            @enderror
                                        </div>
                                    @endforeach
                                </div>
                                <div class="ps-footer">
                                    <x-ui.button type="submit" variant="primary">Update password</x-ui.button>
                                </div>
                            </form>
                        </section>

                        {{-- Privacy (students only) --}}
                        @if ($hasPrivacyTab)
                            <section class="ui-card ps-panel border" role="tabpanel" id="ps-panel-privacy" aria-labelledby="ps-tab-privacy"
                                tabindex="0" x-show="tab === 'privacy'" x-cloak>
                                <h2 class="ps-panel__title">Privacy</h2>
                                <p class="ps-panel__desc">Control what your teachers can see about your independent practice.</p>

                                <form method="POST" action="{{ route('profile.sharing.update') }}">
                                    @csrf
                                    @method('PUT')
                                    <label class="ps-toggle">
                                        <span class="ps-switch">
                                            <input type="checkbox" name="share_independent_practice" value="1"
                                                {{ old('share_independent_practice', $user->share_independent_practice) ? 'checked' : '' }}>
                                            <span class="ps-switch__track" aria-hidden="true"></span>
                                        </span>
                                        <span class="ps-toggle__text">
                                            Share my independent practice test results with my teachers
                                            <small>Off by default. When on, teachers you share a class with can see your
                                                independent (non-assignment) practice results alongside assignment results on
                                                your progress page, clearly labeled as shared practice.</small>
                                        </span>
                                    </label>
                                    <div class="ps-footer">
                                        <x-ui.button type="submit" variant="primary">Save privacy setting</x-ui.button>
                                    </div>
                                </form>
                            </section>
                        @endif
                    </div>
                </div>
            </div>
        </main>
    </div>
</x-layouts.student>
