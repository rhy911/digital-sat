@php
    $channels = \App\Services\CommerceService::supportChannels();
    $user = auth()->user();
    $signedIn = $user && ! $user->is_guest;
@endphp
<x-layouts.landing title="SAT Classes & Tutoring — DFET SAT" description="Structured SAT Foundation, SAT Intensive, and 1-on-1 tutoring built around your diagnostic score report and progress tracking.">
    <section class="public-classes-hero">
        <div class="public-wrap">
            <div class="public-classes-hero__copy">
                <p class="public-eyebrow">Guided SAT coaching</p>
                <h1>Guided SAT classes built around your real practice data.</h1>
                <p class="public-lede">Combine structured lessons with adaptive DFET SAT practice tests, verified score reports, and pacing diagnostics—so every study hour targets the skills that move your score.</p>
                <div class="public-actions">
                    <x-ui.button href="{{ route('public-trial.index') }}" class="min-h-[3.15rem] rounded-xl px-5 text-base">Start with a free diagnostic</x-ui.button>
                    <x-ui.button variant="secondary" href="#contact" class="min-h-[3.15rem] rounded-xl px-5 text-base">Contact the center</x-ui.button>
                </div>
            </div>
        </div>
    </section>

    <section class="public-section public-section--white" aria-labelledby="classes-flow-title">
        <div class="public-wrap">
            <h2 id="classes-flow-title" class="public-wide-heading">How classes work</h2>
            <p class="public-copy">Start with a real test experience before choosing a track.</p>
            <ol class="public-steps">
                <li>
                    <span class="public-step-num">Step 1</span>
                    <h3>Take a free diagnostic</h3>
                    <p>Complete a module or full adaptive practice test on DFET SAT without creating an account.</p>
                </li>
                <li>
                    <span class="public-step-num">Step 2</span>
                    <h3>Review your score report</h3>
                    <p>Discuss your section balance, pacing habits, and missed skill domains directly with the center.</p>
                </li>
                <li>
                    <span class="public-step-num">Step 3</span>
                    <h3>Join the right study track</h3>
                    <p>Follow structured assignments, timed checkpoints, and detailed explanation reviews in one workspace.</p>
                </li>
            </ol>
        </div>
    </section>

    <section class="public-section public-section--canvas" id="tracks" aria-labelledby="classes-tracks-title">
        <div class="public-wrap">
            <h2 id="classes-tracks-title" class="public-wide-heading">Study tracks</h2>
            <p class="public-copy">Three focused formats aligned to your current baseline and test timeline.</p>
            <div class="public-tracks">
                <article class="public-track">
                    <div class="public-track__meta"><span class="public-track__num">01</span><span>Core accuracy</span></div>
                    <h3>SAT Foundation</h3>
                    <p>Build dependable accuracy across core Reading and Writing conventions and essential Math concepts before rushing timed sections.</p>
                    <ul>
                        <li>Passage structure and Standard English conventions</li>
                        <li>Linear equations, ratios, and data interpretation</li>
                        <li>Guided untimed drills paired with weekly section checks</li>
                    </ul>
                    <p class="public-track__note">Contact the center for current schedules and tuition.</p>
                </article>
                <article class="public-track">
                    <div class="public-track__meta"><span class="public-track__num">02</span><span>Module 2 pacing</span></div>
                    <h3>SAT Intensive</h3>
                    <p>Sharpen speed and composure on adaptive Module 2 difficulty through full-length simulations and deep error classification.</p>
                    <ul>
                        <li>Full adaptive practice tests under exam timing</li>
                        <li>Pacing strategy for hard Reading and Math sets</li>
                        <li>Weekly review of repeat mistake patterns</li>
                    </ul>
                    <p class="public-track__note">Contact the center for current schedules and tuition.</p>
                </article>
                <article class="public-track">
                    <div class="public-track__meta"><span class="public-track__num">03</span><span>Custom study plan</span></div>
                    <h3>1-on-1 Tutoring</h3>
                    <p>Work directly with an instructor on a tailored plan built around your DFET SAT diagnostic data, timing logs, and target test date.</p>
                    <ul>
                        <li>Custom weekly assignments tied to weak skill domains</li>
                        <li>1-on-1 walkthroughs of missed practice questions</li>
                        <li>Shared progress reports for students and families</li>
                    </ul>
                    <p class="public-track__note">Contact the center for current schedules and tuition.</p>
                </article>
            </div>
        </div>
    </section>

    <section class="public-section public-section--white" id="contact" aria-labelledby="classes-contact-title">
        <div class="public-wrap">
            <div class="public-contact-head">
                <div>
                    <h2 id="classes-contact-title" class="public-wide-heading">Talk with the center</h2>
                    <p class="public-copy">Share your recent practice score or upcoming test date and we will recommend a suitable study plan.</p>
                </div>
                <div class="public-actions">
                    @if ($signedIn && config('commerce.enabled'))
                        <x-ui.button href="{{ route('commerce.store') }}#tutors" class="min-h-[2.75rem] rounded-xl px-5">Send an in-app tutor request</x-ui.button>
                    @else
                        <x-ui.button href="{{ route('public-trial.index') }}" variant="secondary" class="min-h-[2.75rem] rounded-xl px-5">Take a free practice test first</x-ui.button>
                    @endif
                </div>
            </div>
            @if ($channels !== [])
                <div class="public-contact-grid">
                    @foreach ($channels as $channel)
                        <a class="public-contact-card" href="{{ $channel['href'] }}" @if($channel['external']) target="_blank" rel="noopener noreferrer" @endif>
                            <span>{{ $channel['label'] }}</span>
                            <strong>{{ $channel['detail'] }}</strong>
                        </a>
                    @endforeach
                </div>
            @else
                <div class="public-contact-fallback">
                    <p>Center direct contact channels are being updated. Start with a free practice diagnostic now, or sign in to send an in-app tutor request.</p>
                </div>
            @endif
        </div>
    </section>
</x-layouts.landing>