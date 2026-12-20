<x-commerce.shell title="Practice store" :user="$user">
    <header class="commerce-heading">
        <div>
            <h1>SAT practice, your way.</h1>
            <p>Unlock full adaptive tests, build your multi-test score trend, and track pacing and mistake patterns over time.</p>
            <p class="commerce-trust-line">1 token = 1,000 VND · Pay directly via VietQR or wallet tokens · Instant unlock · No auto-renewal</p>
        </div>
        @if($user && !$user->is_guest)
            <a class="commerce-wallet-link" href="{{ route('commerce.wallet') }}"><span>Your balance</span><strong>{{ number_format($user->token_balance) }} tokens</strong><small>Wallet and purchases</small></a>
        @endif
    </header>
    <nav class="commerce-section-nav" aria-label="Browse practice options">
        @if($plans->isNotEmpty())<a href="#plans">Monthly plans</a>@endif
        <a href="#tests">Individual tests</a>
        <a href="#faq">Common questions</a>
        <a href="#tutors">Tutor support</a>
    </nav>
    @unless(config('commerce.payments_enabled'))
        <div class="commerce-notice commerce-notice--warning"><p><strong>Online payments are not available yet.</strong> You can use existing tokens to buy practice access. Contact the center for token support. <x-commerce.support-links /></p></div>
    @endunless
    @if($plans->isNotEmpty())
        <section class="commerce-section" id="plans" aria-labelledby="plans-title">
            <div class="commerce-section-heading"><div><h2 id="plans-title">Receive tests every month</h2><p>Two tests unlocked now, two on each monthly anniversary. Keep every test permanently with full reports and analytics. Pay once, with no automatic renewal.</p></div></div>
            @if($activePlan)<div class="commerce-notice commerce-notice--info"><p>Your current plan is active until {{ \Carbon\Carbon::parse($activePlan->ends_at)->format('d M Y') }}. <a href="{{ route('commerce.wallet') }}#deliveries">View your deliveries</a>. You can choose another plan after it ends.</p></div>@endif
            @php
                $paidFullLifetime = $offers
                    ->filter(fn ($offer) => ! $offer->is_free && in_array($offer->currentTest()?->test_type, [\App\Models\Test::TYPE_FULL, \App\Models\Test::TYPE_ADAPTIVE_FULL], true))
                    ->avg('lifetime_tokens') ?: 49;
            @endphp
            <div class="commerce-plans">
                @foreach($plans as $plan)
                    @php
                        $totalTests = max(1, $plan->months * $plan->tests_per_release);
                        $perTestTokens = round($plan->price_tokens / $totalTests, 1);
                        $perTestLabel = rtrim(rtrim(number_format($perTestTokens, 1), '0'), '.');
                        $savePercent = $paidFullLifetime > 0 ? max(0, (int) round((1 - ($perTestTokens / $paidFullLifetime)) * 100)) : 0;
                        $isFeatured = $plans->count() > 1 && ($plan->months >= 6 || $loop->last);
                    @endphp
                    <article @class(['commerce-plan', 'commerce-plan--featured' => $isFeatured])>
                        <p class="commerce-badge-row">
                            <span @class(['commerce-badge', 'commerce-badge--featured' => $isFeatured])>{{ $isFeatured ? 'Best value' : 'Starter plan' }}</span>
                            @if($savePercent > 0)<span class="commerce-badge commerce-badge--save">Save {{ $savePercent }}%</span>@endif
                        </p>
                        <h3>{{ $plan->name }}</h3>
                        <p class="commerce-plan-quantity"><strong>{{ $totalTests }} tests</strong> across {{ $plan->months }} monthly releases · ~{{ $perTestLabel }} tokens/test</p>
                        <ul class="commerce-benefits">
                            <li>{{ $plan->tests_per_release }} full adaptive tests delivered immediately</li>
                            <li>Unlimited retakes, section practice, explanations &amp; reports</li>
                            <li>Multi-test score trajectory, pacing &amp; mistake analytics</li>
                            <li>Tests you already own are replaced automatically</li>
                        </ul>
                        @if($activePlan)
                            <p class="commerce-price"><strong>{{ number_format($plan->price_tokens) }} <span>tokens</span></strong><small>{{ number_format($plan->price_tokens * \App\Services\CommerceService::TOKEN_VALUE_VND) }} VND</small></p>
                            <x-ui.button :href="route('commerce.wallet').'#deliveries'" variant="secondary">View current plan</x-ui.button>
                        @else
                            <x-commerce.buy kind="plan" :tokens="$plan->price_tokens" :plan="$plan" :variant="$isFeatured || $plans->count() === 1 ? 'primary' : 'secondary'" :label="$user && !$user->is_guest ? 'Choose this plan' : 'Sign in to choose this plan'" />
                        @endif
                    </article>
                @endforeach
            </div>
            @if(isset($releaseOffers) && $releaseOffers->isNotEmpty() && isset($currentRelease))
                <div class="commerce-release-preview">
                    <div>
                        <strong>Included in this month's release ({{ \Carbon\Carbon::createFromFormat('Y-m', $currentRelease->month)->format('M Y') }})</strong>
                        <p class="commerce-muted">Already own one of these? We automatically swap in another test from our curated replacement pool so you never get duplicates.</p>
                    </div>
                    <ul>
                        @foreach($releaseOffers as $releaseOffer)
                            @php
                                $releaseTest = $releaseOffer->currentTest();
                                $stats = $releaseTest ? ($testStats[$releaseTest->id] ?? null) : null;
                            @endphp
                            @if($releaseTest)
                                <li>
                                    <strong>{{ $releaseTest->title }}</strong>
                                    @if($stats)<small>{{ $stats['duration'] }} min · {{ $stats['questions'] }} questions{{ $stats['adaptive'] ? ' · Adaptive' : '' }}</small>@endif
                                </li>
                            @endif
                        @endforeach
                    </ul>
                </div>
            @else
                <p class="commerce-muted commerce-footnote">The center selects each release. Each test you receive includes permanent access, even after the plan ends.</p>
            @endif
        </section>
    @endif
    <section class="commerce-section" id="tests" aria-labelledby="tests-title">
        <div class="commerce-section-heading"><div><h2 id="tests-title">Choose a practice test</h2><p>Own a test for unlimited practice, or try one full timed attempt.</p></div></div>
        <div class="commerce-tier-compare" aria-label="Free versus token access comparison">
            <div class="commerce-tier-grid">
                <div>
                    <p class="commerce-badge-row"><span class="commerce-badge">Free forever</span><span class="commerce-badge">0 tokens</span></p>
                    <ul>
                        <li>Untimed 12-question interface demo</li>
                        <li>Free trial module and adaptive full test</li>
                        <li>Instant partial score and sample review</li>
                        <li>Teacher-assigned classroom practice</li>
                    </ul>
                </div>
                <div>
                    <p class="commerce-badge-row"><span class="commerce-badge commerce-badge--save">Unlocked with tokens</span><span class="commerce-badge">Flexible access</span></p>
                    <ul>
                        <li>Full adaptive practice test catalog</li>
                        <li>Unlimited retakes and section-by-section practice</li>
                        <li>Complete worked explanations and mistake analysis</li>
                        <li>Multi-test score trajectory and pacing analytics</li>
                    </ul>
                </div>
            </div>
            <p class="commerce-tier-note">Choose lifetime access or one timed attempt per test. Upgrading after a paid attempt includes an automatic 30% discount.</p>
        </div>
        <div class="commerce-tests">
            @forelse($offers as $offer)
                @php($test = $offer->currentTest())
                @php($state = $states[$offer->id] ?? null)
                @php($stats = $testStats[$test->id] ?? null)
                @php($composition = $testCompositions[$test->id] ?? null)
                <article class="commerce-test" id="offer-{{ $offer->id }}" aria-labelledby="offer-title-{{ $offer->id }}">
                    <div class="commerce-test-copy">
                        <h3 id="offer-title-{{ $offer->id }}">{{ $test->title }}</h3>
                        @if($test->description)<p>{{ \Illuminate\Support\Str::limit($test->description, 240) }}</p>@endif
                        <ul class="commerce-spec-list">
                            <li>{{ \App\Models\Test::libraryTypeOptions()[$test->test_type] ?? 'Practice test' }}</li>
                            @if($stats && $stats['duration'] > 0)<li>{{ $stats['duration'] }} min</li>@endif
                            @if($stats && $stats['questions'] > 0)<li>{{ $stats['questions'] }} questions</li>@endif
                            <li>Worked explanations &amp; IRT score estimate</li>
                        </ul>
                        @if($composition && ($composition['total'] ?? 0) > 0)
                            <details class="commerce-composition">
                                <summary>{{ !empty($composition['is_adaptive']) ? 'View adaptive question pool' : 'View test composition' }}</summary>
                                <div class="commerce-composition__body">
                                    <p class="commerce-composition__diff">
                                        @if($composition['easy'] > 0)<span><strong>{{ $composition['easy'] }}</strong> Easy</span>@endif
                                        @if($composition['medium'] > 0)<span><strong>{{ $composition['medium'] }}</strong> Medium</span>@endif
                                        @if($composition['hard'] > 0)<span><strong>{{ $composition['hard'] }}</strong> Hard</span>@endif
                                    </p>
                                    @if(!empty($composition['domains']))
                                        <p class="commerce-composition__domains">
                                            Top domains: {{ collect($composition['domains'])->map(fn ($d) => $d['label'].' ('.$d['count'].')')->implode(' · ') }}
                                        </p>
                                    @endif
                                </div>
                            </details>
                        @endif
                    </div>
                    @if($offer->is_free)
                        <div class="commerce-ready">
                            <div class="commerce-ready-head"><h4>Free practice</h4><span class="commerce-status" data-status="paid">Free</span></div>
                            <p>Explore this test without spending tokens.</p>
                            @if($user && !$user->is_guest)<x-ui.button variant="secondary" :href="route('home.practice', ['test_id' => $test->id])">Open this test</x-ui.button>
                            @else<form method="POST" action="{{ route('public-trial.start') }}">@csrf<input type="hidden" name="test_ulid" value="{{ $test->ulid }}"><x-ui.button type="submit" variant="secondary">Start free practice</x-ui.button></form>@endif
                        </div>
                    @elseif($state && ($state['unlimited'] || $state['has_pass']))
                        <div class="commerce-ready">
                            <div class="commerce-ready-head"><h4>{{ $state['unlimited'] ? 'Access ready' : 'Practice pass ready' }}</h4><span class="commerce-status" data-status="paid">{{ $state['unlimited'] ? 'Ready' : 'Pass ready' }}</span></div>
                            <p>{{ $state['unlimited'] ? 'Full-test retakes and individual section practice are included.' : 'One full test attempt is ready. Continuing the same attempt is free.' }}</p>
                            <x-ui.button variant="secondary" :href="route('home.practice', ['test_id' => $test->id])">Open this test</x-ui.button>
                            @if(!$state['unlimited'])<details><summary>Upgrade to lifetime access</summary><p>Your unused pass remains on your account. Contact the center if you want it refunded before upgrading. <x-commerce.support-links /></p><x-commerce.buy kind="lifetime" :tokens="$state['lifetime_tokens']" :offer="$offer" /></details>@endif
                        </div>
                    @else
                        <div class="commerce-access-options">
                            <section class="commerce-option-card commerce-option-card--lifetime" aria-label="Lifetime access for {{ $test->title }}">
                                <h4>Lifetime access</h4><p>Unlimited retakes, section practice &amp; multi-test analytics.</p>
                                @if($state && $state['lifetime_tokens'] < $offer->lifetime_tokens)<p class="commerce-discount">Your {{ $offer->upgrade_discount_percent }}% paid-attempt upgrade discount is included.</p>@endif
                                <x-commerce.buy kind="lifetime" :tokens="$state['lifetime_tokens'] ?? $offer->lifetime_tokens" :offer="$offer" label="Choose lifetime access" variant="primary" />
                            </section>
                            @if(in_array($test->test_type, [\App\Models\Test::TYPE_FULL, \App\Models\Test::TYPE_ADAPTIVE_FULL], true))
                                <section class="commerce-option-card" aria-label="One attempt for {{ $test->title }}">
                                    <h4>One full attempt</h4><p>One timed attempt with explanations &amp; report. Resuming is free.</p>
                                    <p class="commerce-muted">Repeat attempts: {{ $offer->retake_tokens }} tokens each.</p>
                                    <x-commerce.buy kind="attempt" :tokens="$state['attempt_tokens'] ?? $offer->first_attempt_tokens" :offer="$offer" label="Choose one attempt" variant="secondary" />
                                </section>
                            @endif
                        </div>
                    @endif
                </article>
            @empty
                <div class="commerce-empty"><h3>Practice tests are being prepared.</h3><p>The center will publish its offers here. You can explore free practice in the meantime.</p><x-ui.button :href="route('public-trial.index')">Explore free practice</x-ui.button></div>
            @endforelse
        </div>
    </section>
    <section class="commerce-section commerce-faq" id="faq" aria-labelledby="commerce-faq-title">
        <div class="commerce-section-heading"><div><h2 id="commerce-faq-title">Common questions</h2><p>Clear rules before you spend a token.</p></div></div>
        <div class="commerce-faq-list">
            <details><summary>How do tokens and direct VietQR payments work?</summary><p>1 token equals 1,000 VND. You can top up your wallet once or pay directly per purchase via VietQR / bank transfer through payOS. Tokens in your wallet never expire.</p></details>
            <details><summary>How does the 30% lifetime upgrade discount work?</summary><p>Once you use a paid single-attempt pass on a test, lifetime access for that test drops by {{ $offers->first()?->upgrade_discount_percent ?? 30 }}% (rounded up to the nearest whole token) automatically.</p></details>
            @if($plans->isNotEmpty())<details><summary>What if a monthly release includes a test I already own?</summary><p>The delivery scheduler checks your account and swaps in an unowned test from that month's replacement pool. If stock is temporarily short, your tests remain owed until fulfilled.</p></details>@endif
            @if((int) config('commerce.referral_tokens', 0) > 0)<details><summary>Can I earn tokens by referring a friend?</summary><p>Yes. When a friend you refer completes their first paid purchase, contact the center with both account emails to receive {{ number_format((int) config('commerce.referral_tokens')) }} tokens in your wallet. <x-commerce.support-links /></p></details>@endif
            <details><summary>How do support and refunds work?</summary><p>Every order keeps a permanent reference in your Wallet. Need help with a payment, unused pass, or token adjustment? Contact the center with your order reference. <x-commerce.support-links /></p></details>
        </div>
    </section>
    <section class="commerce-section commerce-tutor" id="tutors" aria-labelledby="tutor-title">
        <div>
            <h2 id="tutor-title">Want help with a tutor?</h2>
            <p>Tell the center what you need. We will contact you to discuss a suitable tutor. This request does not make a booking or payment.</p>
            <x-commerce.support-links />
        </div>
        @if($user && !$user->is_guest)
            <form method="POST" action="{{ route('commerce.tutor') }}" class="commerce-form"><input type="hidden" name="_form" value="tutor">@csrf
                <label>Phone number or email<input name="contact" value="{{ old('contact', $user->email) }}" required maxlength="200" autocomplete="email"></label>
                <label>What would you like help with?<textarea name="message" required maxlength="3000" rows="3">{{ old('message') }}</textarea></label>
                <x-ui.button type="submit">Request tutor information</x-ui.button>
            </form>
        @else
            <div class="commerce-tutor-guest">
                <p>Sign in with your student account to send an in-app tutor request, or reach the center directly using the support channels beside this.</p>
                <x-ui.button :href="route('signin')" variant="secondary">Sign in to send a request</x-ui.button>
            </div>
        @endif
    </section>
</x-commerce.shell>
