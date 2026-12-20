<x-layouts.landing title="Free SAT practice — DFET SAT">
    <section class="bg-[var(--public-canvas)] px-5 py-12 sm:px-6 lg:py-16">
        <div class="mx-auto max-w-6xl">
            <header class="max-w-3xl">
                <h1 class="text-4xl font-extrabold tracking-tight text-[var(--public-navy)] sm:text-5xl">Try SAT practice.</h1>
                <p class="mt-5 text-lg leading-8 text-[var(--public-muted)]">Choose a free test selected by the center. Start without an account, then sign up to save your results and unlock the full review.</p>
            </header>
            @if(session('error'))<p role="alert" class="mt-8 rounded-xl border border-amber-300 bg-amber-50 p-4 text-amber-950">{{ session('error') }}</p>@endif
            @if($attempts->isNotEmpty())
                <section class="mt-10" aria-labelledby="recent-practice-title">
                    <h2 id="recent-practice-title" class="text-2xl font-bold">Your recent practice</h2>
                    <ul class="mt-4 divide-y divide-slate-200">
                        @foreach($attempts as $attempt)
                            <li class="flex flex-wrap items-center justify-between gap-4 py-4">
                                <strong>{{ $attempt->test?->title }}</strong>
                                <x-ui.button variant="secondary" :href="$attempt->status === 'completed' ? route('public-trial.result', $attempt) : route('engine.session', ['ulid' => $attempt->currentModule?->ulid, 'attempt' => $attempt->ulid])">{{ $attempt->status === 'completed' ? 'View result' : 'Continue attempt' }}</x-ui.button>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
            <section class="mt-10" aria-labelledby="free-tests-title">
                <h2 id="free-tests-title" class="text-2xl font-bold">Available free tests</h2>
                <div class="mt-4 divide-y divide-slate-200">
                    @forelse($freeTests as $test)
                        <article class="flex flex-wrap items-center justify-between gap-6 py-6">
                            <div class="min-w-0 max-w-3xl"><h3 class="text-xl font-bold">{{ $test->title }}</h3><p class="mt-2 leading-7 text-[var(--public-muted)]">{{ \Illuminate\Support\Str::limit($test->description, 200) }}</p></div>
                            <form method="POST" action="{{ route('public-trial.start') }}">@csrf<input type="hidden" name="test_ulid" value="{{ $test->ulid }}"><x-ui.button type="submit">Start free practice</x-ui.button></form>
                        </article>
                    @empty
                        <div class="py-6"><h3 class="text-xl font-bold">More free practice is being prepared.</h3><p class="mt-2 leading-7">The center chooses which tests are free. You can explore the test interface now.</p></div>
                    @endforelse
                </div>
            </section>
            <section class="mt-10" aria-labelledby="demo-title">
                <h2 id="demo-title" class="text-2xl font-bold">Explore the test tools</h2>
                <p class="mt-3 mb-5 max-w-3xl leading-7">The interface demo is untimed and does not create a practice result.</p>
                <x-ui.button :href="route('public-trial.demo', 'reading_writing')" variant="secondary">Explore the interface</x-ui.button>
            </section>
        </div>
    </section>
</x-layouts.landing>
