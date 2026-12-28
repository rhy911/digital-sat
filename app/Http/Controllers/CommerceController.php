<?php

namespace App\Http\Controllers;

use App\Models\CommerceOffer;
use App\Models\CommerceOrder;
use App\Models\CommercePlan;
use App\Models\CommerceRelease;
use App\Models\Module;
use App\Models\Question;
use App\Models\Test;
use App\Models\User;
use App\Services\CommerceService;
use App\Services\TestStructureService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class CommerceController extends Controller
{
    public function __construct(private CommerceService $commerce) {}

    public function index(Request $request): View
    {
        abort_unless(config('commerce.enabled'), 404);
        $withModules = ['test.sections.modules' => fn ($q) => $q->withCount('questions'), 'test.family.currentPublishedTest.sections.modules' => fn ($q) => $q->withCount('questions')];
        $currentRelease = CommerceRelease::where('month', now()->format('Y-m'))->where('published', true)->first();
        $releaseIds = ($currentRelease && ! empty($currentRelease->offer_ids))
            ? array_values(array_map('intval', $currentRelease->offer_ids))
            : [];
        $loadedOffers = CommerceOffer::query()
            ->where(function ($query) use ($releaseIds): void {
                $query->where('listed', true);
                if ($releaseIds !== []) {
                    $query->orWhereIn('id', $releaseIds);
                }
            })
            ->with($withModules)
            ->orderBy('id')
            ->get();
        $offers = $loadedOffers->filter(fn (CommerceOffer $offer) => $offer->listed && $offer->liveTest() !== null)->values();
        $user = $request->user();
        $states = $user && ! $user->is_guest ? $this->commerce->accessStatesForOffers($user, $offers) : [];

        $releaseOffers = collect();
        if ($releaseIds !== []) {
            $offersById = $loadedOffers->keyBy('id');
            $releaseOffers = collect($releaseIds)
                ->map(fn (int $id) => $offersById->get($id))
                ->filter(fn (?CommerceOffer $offer) => $offer && ! $offer->is_free && $offer->liveTest() !== null)
                ->values();
        }

        $allTests = $offers->map(fn (CommerceOffer $offer) => $offer->currentTest())
            ->merge($releaseOffers->map(fn (CommerceOffer $offer) => $offer->currentTest()))
            ->filter()
            ->unique('id');

        $testStats = $allTests->mapWithKeys(function (Test $test): array {
            $isFull = in_array($test->test_type, [Test::TYPE_FULL, Test::TYPE_ADAPTIVE_FULL], true);
            $duration = $isFull
                ? (2 * Module::RW_DURATION) + (2 * Module::MATH_DURATION)
                : ($test->total_duration_minutes ?: (int) $test->sections->sum(fn ($section) => $section->modules->unique('module_number')->sum('duration_minutes')));
            $questions = (int) $test->sections->sum(fn ($section) => $section->modules->unique('module_number')->sum(fn ($module) => (int) ($module->questions_count ?? $module->total_questions ?? 0)));
            if ($questions === 0 && $isFull) {
                $questions = (2 * Module::RW_QUESTIONS) + (2 * Module::MATH_QUESTIONS);
            }

            return [$test->id => ['duration' => $duration, 'questions' => $questions, 'adaptive' => $test->test_type === Test::TYPE_ADAPTIVE_FULL]];
        })->all();
        $testCompositions = Test::compositionByTestIds($allTests->pluck('id')->all());

        return view('commerce.store', [
            'offers' => $offers, 'states' => $states, 'plans' => CommercePlan::where('listed', true)->orderBy('months')->get(), 'user' => $user,
            'activePlan' => $user && ! $user->is_guest ? DB::table('commerce_enrollments')->where('user_id', $user->id)->where('ends_at', '>', now())->first() : null,
            'currentRelease' => $currentRelease,
            'releaseOffers' => $releaseOffers,
            'testStats' => $testStats,
            'testCompositions' => $testCompositions,
        ]);
    }

    public function wallet(Request $request): View
    {
        $user = $this->buyer($request);
        $ownedIds = DB::table('commerce_accesses')->where('user_id', $user->id)->pluck('offer_id');
        $deliveries = DB::table('commerce_deliveries as d')->join('commerce_enrollments as e', 'e.id', '=', 'd.enrollment_id')
            ->where('e.user_id', $user->id)->select('d.*')->orderBy('d.due_at')->get();
        $entries = DB::table('commerce_token_entries')->where('user_id', $user->id)->latest('id')->limit(30)->get();
        $entryOrderIds = $entries->pluck('order_id')->filter()->unique()->values();
        $ordersById = $entryOrderIds->isEmpty() ? collect() : CommerceOrder::whereIn('id', $entryOrderIds)->get()->keyBy('id');

        $req = $request->integer('amount_vnd');
        $prefillAmount = ($req >= CommerceService::TOPUP_MIN_VND && $req <= CommerceService::TOPUP_MAX_VND && $req % CommerceService::TOPUP_STEP_VND === 0) ? $req : null;

        return view('commerce.wallet', [
            'user' => $user->fresh(), 'orders' => CommerceOrder::where('user_id', $user->id)->latest('id')->paginate(15),
            'entries' => $entries,
            'ordersById' => $ordersById,
            'owned' => CommerceOffer::whereIn('id', $ownedIds)->with('test.family.currentPublishedTest')->get(),
            'passes' => CommerceOffer::whereIn('id', DB::table('commerce_passes')->where('user_id', $user->id)->whereNull('consumed_at')->select('offer_id'))->with('test.family.currentPublishedTest')->get(),
            'deliveries' => $deliveries,
            'hasPlans' => CommercePlan::where('listed', true)->exists(),
            'freeTestsCount' => CommerceOffer::where('listed', true)
                ->where('is_free', true)
                ->with('test.family.currentPublishedTest')
                ->get()
                ->filter(fn (CommerceOffer $offer) => $offer->liveTest() !== null)
                ->count(),
            'prefillAmount' => $prefillAmount,
            'returnUrl' => $this->safeReturnUrl($request->query('return')),
        ]);
    }

    public function checkout(Request $request): View|RedirectResponse
    {
        $user = $this->buyer($request);
        $data = $request->validate([
            'kind' => ['required', Rule::in(['topup', 'lifetime', 'attempt', 'plan'])],
            'offer_id' => ['nullable', 'integer', 'exists:commerce_offers,id'],
            'plan_id' => ['nullable', 'integer', 'exists:commerce_plans,id'],
            'amount_vnd' => ['nullable', 'integer'],
        ]);
        try {
            $quote = $this->commerce->quote($user, $data);
        } catch (HttpExceptionInterface $exception) {
            if (! in_array($exception->getStatusCode(), [409, 422], true)) {
                throw $exception;
            }
            if ($data['kind'] === 'topup') {
                return redirect()->to(route('commerce.wallet').'#topup')
                    ->withInput($request->query() + ['_form' => 'topup'])
                    ->withErrors(['amount_vnd' => $exception->getMessage()]);
            }

            return redirect()->route('commerce.store')->withErrors(['purchase' => $exception->getMessage()]);
        }

        return view('commerce.checkout', $quote + [
            'user' => $user,
            'kind' => $data['kind'],
            'hasUnusedPass' => $quote['offer'] ? $this->commerce->hasPass($user, $quote['offer']) : false,
            'returnUrl' => $data['kind'] === 'topup' ? $this->safeReturnUrl($request->query('return')) : null,
        ]);
    }

    public function purchase(Request $request): RedirectResponse
    {
        $user = $this->buyer($request);
        $data = $request->validate([
            'kind' => ['required', Rule::in(['topup', 'lifetime', 'attempt', 'plan'])],
            'method' => ['required', Rule::in(['tokens', 'payos'])],
            'offer_id' => ['nullable', 'integer', 'exists:commerce_offers,id'],
            'plan_id' => ['nullable', 'integer', 'exists:commerce_plans,id'],
            'amount_vnd' => ['nullable', 'integer'],
            'idempotency_key' => ['required', 'uuid'],
            'quoted_tokens' => ['nullable', 'integer', 'min:1'],
            'return' => ['nullable', 'string', 'max:500'],
        ]);
        $data['return_url'] = $data['kind'] === 'topup' ? $this->safeReturnUrl($data['return'] ?? null) : null;
        unset($data['return']);

        try {
            $order = $this->commerce->purchase($user, $data);
        } catch (HttpExceptionInterface $exception) {
            if ($request->expectsJson() || ! in_array($exception->getStatusCode(), [409, 422, 503], true)) {
                throw $exception;
            }

            return back()->withInput($request->except('_token'))->withErrors(['purchase' => $exception->getMessage() ?: 'This purchase is not available. Please choose another option.']);
        }

        if ($order->method === 'payos' && $order->status === 'pending' && $order->checkout_url) {
            return redirect()->away($order->checkout_url);
        }

        return redirect()->route('commerce.orders.show', $order->ulid);
    }

    public function order(Request $request, CommerceOrder $order): View|JsonResponse
    {
        $user = $this->buyer($request);
        abort_unless((int) $order->user_id === (int) $user->id || $user->role === 'admin', 404);
        if ($request->expectsJson()) {
            return response()->json(['status' => $order->status, 'fulfilled' => $order->fulfilled_at !== null]);
        }

        $deliveredTests = collect();
        if ($order->kind === 'plan' && $order->fulfilled_at) {
            $rawOfferIds = DB::table('commerce_deliveries as d')
                ->join('commerce_enrollments as e', 'e.id', '=', 'd.enrollment_id')
                ->where('e.order_id', $order->id)
                ->whereNotNull('d.delivered_at')
                ->orderBy('d.period')
                ->pluck('d.offer_ids');
            $deliveredOfferIds = $rawOfferIds
                ->flatMap(function ($raw): array {
                    $decoded = is_string($raw) ? json_decode($raw, true) : $raw;

                    return is_array($decoded) ? $decoded : [];
                })
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
            if ($deliveredOfferIds !== []) {
                $deliveredTests = CommerceOffer::whereIn('id', $deliveredOfferIds)
                    ->with('test.family.currentPublishedTest')
                    ->get()
                    ->map(fn (CommerceOffer $offer) => $offer->currentTest())
                    ->filter()
                    ->values();
            }
        }

        return view('commerce.order', [
            'user' => $user,
            'order' => $order,
            'test' => $order->offer_id ? CommerceOffer::find($order->offer_id)?->currentTest() : null,
            'deliveredTests' => $deliveredTests,
        ]);
    }

    public function checkOrder(Request $request, CommerceOrder $order): RedirectResponse
    {
        $user = $this->buyer($request);
        abort_unless((int) $order->user_id === (int) $user->id || $user->role === 'admin', 404);
        try {
            $this->commerce->reconcile($order);
        } catch (\Throwable $exception) {
            Log::warning('Commerce order check failed.', ['order_id' => $order->id, 'exception' => $exception::class]);

            return back()->with('error', 'We could not check the payment yet. Please try again shortly.');
        }

        return back()->with('success', 'Payment status checked.');
    }

    public function webhook(Request $request): JsonResponse
    {
        try {
            $data = $this->commerce->payos()->webhooks->verify($request->all(), ['asArray' => true]);
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            Log::warning('Commerce webhook verification failed.', ['exception' => $exception::class]);

            return response()->json(['error' => 'Invalid payment notification.'], 400);
        }
        if (($data['code'] ?? '') === '00' && ($data['currency'] ?? '') === 'VND') {
            $this->commerce->confirmPayment((int) $data['orderCode'], (int) $data['amount'], (string) ($data['reference'] ?? ''));
        }

        return response()->json(['success' => true]);
    }

    public function tutor(Request $request): RedirectResponse
    {
        $user = $this->buyer($request);
        $data = $request->validate(['contact' => ['required', 'string', 'max:200'], 'message' => ['required', 'string', 'max:3000']]);
        DB::table('commerce_tutor_requests')->insert($data + ['user_id' => $user->id, 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('success', 'Your request has been sent to the center. We will contact you about a tutor.');
    }

    public function admin(Request $request): View
    {
        $request->validate([
            'section' => ['nullable', Rule::in(['overview', 'orders', 'offers', 'releases', 'plans', 'tutors', 'tokens'])],
            'period' => ['nullable', Rule::in(['30d', '7d', 'today', 'month', 'custom', 'all'])],
            'from' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d', 'after_or_equal:from'],
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['pending', 'paid', 'review', 'failed', 'refunded'])],
            'kind' => ['nullable', Rule::in(['topup', 'lifetime', 'attempt', 'plan', 'product'])],
            'method' => ['nullable', Rule::in(['tokens', 'payos'])],
            'basis' => ['nullable', Rule::in(['created', 'completed'])],
            'delivery' => ['nullable', Rule::in(['due', 'blocked', 'scheduled', 'delivered'])],
            'enrollment' => ['nullable', Rule::in(['active', 'ended'])],
            'tutor_status' => ['nullable', Rule::in(['new', 'contacted', 'closed'])],
            'month' => ['nullable', 'date_format:Y-m'],
        ]);
        $section = $request->input('section') ?: ($request->has('month') ? 'releases' : 'overview');
        $period = $request->input('period') ?: '30d';
        if ($section === 'overview' && $period === 'all') {
            $period = '30d';
        }
        $until = ($period === 'custom' ? Carbon::parse($request->string('to')->toString()) : now())->startOfDay()->addDay();
        $from = match ($period) {
            'custom' => Carbon::parse($request->string('from')->toString())->startOfDay(),
            'today' => today(), '7d' => today()->subDays(6), 'month' => today()->startOfMonth(),
            default => today()->subDays(29),
        };
        if ($from->diffInDays($until) > 366) {
            throw ValidationException::withMessages(['from' => 'Choose a reporting range of at most 366 days.']);
        }
        $reportQuery = ['period' => $period];
        if ($period === 'custom') {
            $reportQuery += ['from' => $from->toDateString(), 'to' => $until->copy()->subDay()->toDateString()];
        }
        $liveOrders = DB::table('commerce_orders')->whereNull('fulfilled_at')->selectRaw("SUM(status = 'review') AS review, SUM(status = 'pending' AND method = 'payos') AS pending")->first();
        $due = DB::table('commerce_deliveries')->whereNull('delivered_at')->where('due_at', '<=', now());
        $attention = [
            'review' => (int) $liveOrders->review, 'pending' => (int) $liveOrders->pending,
            'due' => (clone $due)->count(), 'blocked' => (clone $due)->whereNotNull('error')->count(),
            'tutors' => DB::table('commerce_tutor_requests')->where('status', 'new')->count(),
        ];
        $data = compact('section', 'period', 'from', 'until', 'reportQuery', 'attention') + ['user' => $request->user()];
        $query = trim($request->string('q')->toString());
        if ($section === 'overview') {
            $days = (int) $from->diffInDays($until);
            $previousFrom = $from->copy()->subDays($days);
            $current = $this->periodTotals($from, $until);
            $previous = $this->periodTotals($previousFrom, $from);
            $activePlans = DB::table('commerce_enrollments')->where('starts_at', '<=', now())->where('ends_at', '>', now())->count();
            $daily = DB::table('commerce_orders')->where('status', 'paid')->where('method', 'payos')->whereNotNull('fulfilled_at')
                ->where('fulfilled_at', '>=', $from)->where('fulfilled_at', '<', $until)
                ->selectRaw('DATE(fulfilled_at) AS day, SUM(amount_vnd) AS value')->groupByRaw('DATE(fulfilled_at)')->pluck('value', 'day');
            $trend = [];
            $bucket = $days > 120 ? 'month' : ($days > 45 ? 'week' : 'day');
            for ($day = $from->copy(); $day->lt($until); $day->addDay()) {
                $key = match ($bucket) {
                    'month' => $day->copy()->startOfMonth(), 'week' => $day->copy()->startOfWeek(), default => $day
                };
                $key = $key->toDateString();
                $trend[$key] ??= ['from' => $day->toDateString(), 'to' => $day->toDateString(), 'value' => 0];
                $trend[$key]['to'] = $day->toDateString();
                $trend[$key]['value'] += (int) ($daily[$day->toDateString()] ?? 0);
            }
            $data += compact('current', 'previous', 'previousFrom', 'activePlans', 'trend', 'bucket');
            $data['reviewOrders'] = CommerceOrder::with('user')->where('status', 'review')->whereNull('fulfilled_at')->oldest('id')->limit(5)->get();
            $data['recentOrders'] = CommerceOrder::with('user')->latest('id')->limit(5)->get();
        } elseif ($section === 'orders') {
            $orders = CommerceOrder::with('user');
            $dateColumn = $request->input('basis') === 'completed' ? 'fulfilled_at' : 'created_at';
            if ($period !== 'all') {
                $orders->where($dateColumn, '>=', $from)->where($dateColumn, '<', $until);
            }
            foreach (['status', 'method'] as $filter) {
                if ($request->filled($filter)) {
                    $orders->where($filter, $request->input($filter));
                }
            }
            if ($request->filled('kind')) {
                $request->input('kind') === 'product' ? $orders->where('kind', '!=', 'topup') : $orders->where('kind', $request->input('kind'));
            }
            if ($query !== '') {
                $orders->where(function ($orders) use ($query): void {
                    $orders->where('ulid', 'like', '%'.$query.'%')->orWhereHas('user', fn ($users) => $users->where('name', 'like', '%'.$query.'%')->orWhere('email', 'like', '%'.$query.'%'));
                    if (ctype_digit($query)) {
                        $orders->orWhere('id', $query)->orWhere('user_id', $query);
                    }
                });
            }
            $data['orders'] = $orders->latest('id')->paginate(20)->withQueryString();
        } elseif ($section === 'offers' || $section === 'releases') {
            $data['offers'] = CommerceOffer::with('test.family.currentPublishedTest')->get();
            if ($section === 'offers') {
                $offerTestIds = $data['offers']
                    ->map(fn (CommerceOffer $offer): int => (int) ($offer->currentTest()->id ?? $offer->test_id))
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();
                $data['offerCoverage'] = $this->offerCoverageByTestId($offerTestIds);
                $data['tests'] = Test::query()
                    ->leftJoin('test_families', 'test_families.id', '=', 'tests.test_family_id')
                    ->where('tests.status', 'active')
                    ->whereNull('tests.superseded_at')
                    ->where(function ($query): void {
                        $query->whereNull('tests.test_family_id')
                            ->orWhere(function ($familyQuery): void {
                                $familyQuery->whereNotNull('tests.version_number')
                                    ->where('test_families.is_published', true)
                                    ->whereColumn('test_families.current_published_test_id', 'tests.id');
                            });
                    })
                    ->orderBy('tests.title')
                    ->get(['tests.id', 'tests.title', 'tests.test_family_id']);
            } else {
                $data['releases'] = CommerceRelease::latest('month')->get();
                $deliveries = DB::table('commerce_deliveries as d')->join('commerce_enrollments as e', 'e.id', '=', 'd.enrollment_id')->join('users as u', 'u.id', '=', 'e.user_id')
                    ->select('d.*', 'u.name', 'u.email');
                match ($request->input('delivery', 'due')) {
                    'delivered' => $deliveries->whereNotNull('d.delivered_at'),
                    'scheduled' => $deliveries->whereNull('d.delivered_at')->where('d.due_at', '>', now()),
                    'blocked' => $deliveries->whereNull('d.delivered_at')->where('d.due_at', '<=', now())->whereNotNull('d.error'),
                    default => $deliveries->whereNull('d.delivered_at')->where('d.due_at', '<=', now()),
                };
                $data['deliveries'] = $deliveries->orderBy('d.due_at')->paginate(20)->withQueryString();
            }
        } elseif ($section === 'plans') {
            $data['plans'] = CommercePlan::all();
            $enrollments = DB::table('commerce_enrollments as e')->join('users as u', 'u.id', '=', 'e.user_id')->join('commerce_orders as o', 'o.id', '=', 'e.order_id')
                ->select('e.*', 'u.name', 'u.email', 'o.ulid');
            $request->input('enrollment', 'active') === 'ended' ? $enrollments->where('e.ends_at', '<=', now()) : $enrollments->where('e.starts_at', '<=', now())->where('e.ends_at', '>', now());
            $data['enrollments'] = $enrollments->orderBy('e.ends_at')->paginate(20)->withQueryString();
        } elseif ($section === 'tutors' || $section === 'tokens') {
            $rows = DB::table($section === 'tutors' ? 'commerce_tutor_requests as r' : 'commerce_token_entries as r')->join('users as u', 'u.id', '=', 'r.user_id')->select('r.*', 'u.name', 'u.email');
            if ($period !== 'all') {
                $rows->where('r.created_at', '>=', $from)->where('r.created_at', '<', $until);
            }
            if ($query !== '') {
                $rows->where(fn ($rows) => $rows->where('u.name', 'like', '%'.$query.'%')->orWhere('u.email', 'like', '%'.$query.'%')->orWhere($section === 'tutors' ? 'r.contact' : 'r.reason', 'like', '%'.$query.'%'));
            }
            if ($section === 'tutors' && $request->filled('tutor_status')) {
                $rows->where('r.status', $request->input('tutor_status'));
            }
            $data[$section === 'tutors' ? 'tutors' : 'entries'] = $rows->latest('r.id')->paginate(20)->withQueryString();
        }

        return view('commerce.admin', $data);
    }

    /**
     * @param  list<int>  $testIds
     * @return array<int, array{total: int, explanations: int, mcq_total: int, rationales: int}>
     */
    private function offerCoverageByTestId(array $testIds): array
    {
        if ($testIds === []) {
            return [];
        }

        $rows = DB::table('sections as s')
            ->leftJoin('section_modules as sm', 'sm.section_id', '=', 's.id')
            ->join('modules as m', function ($join): void {
                $join->on('m.section_id', '=', 's.id')
                    ->orOn('m.id', '=', 'sm.module_id');
            })
            ->join('module_questions as mq', 'mq.module_id', '=', 'm.id')
            ->join('questions as q', 'q.id', '=', 'mq.question_id')
            ->leftJoin('question_explanations as qe', 'qe.question_id', '=', 'q.id')
            ->whereIn('s.test_id', $testIds)
            ->whereNull('s.deleted_at')
            ->whereNull('m.deleted_at')
            ->whereNull('q.deleted_at')
            ->distinct()
            ->get([
                's.test_id',
                'q.id as question_id',
                'q.question_type',
                'qe.explanation',
                'qe.rationale_a',
                'qe.rationale_b',
                'qe.rationale_c',
                'qe.rationale_d',
            ]);

        $filled = static fn (?string $v): bool => trim(strip_tags((string) $v)) !== '';
        $coverage = [];
        foreach ($rows as $row) {
            $testId = (int) $row->test_id;
            $coverage[$testId] ??= ['total' => 0, 'explanations' => 0, 'mcq_total' => 0, 'rationales' => 0];
            $coverage[$testId]['total']++;
            if ($filled($row->explanation)) {
                $coverage[$testId]['explanations']++;
            }
            if ($row->question_type === Question::TYPE_MCQ) {
                $coverage[$testId]['mcq_total']++;
                if (
                    $filled($row->rationale_a)
                    && $filled($row->rationale_b)
                    && $filled($row->rationale_c)
                    && $filled($row->rationale_d)
                ) {
                    $coverage[$testId]['rationales']++;
                }
            }
        }

        return $coverage;
    }

    /** @return array<string, int> */
    private function periodTotals(Carbon $from, Carbon $until): array
    {
        $totals = DB::table('commerce_orders')->where('status', 'paid')->whereNotNull('fulfilled_at')
            ->where('fulfilled_at', '>=', $from)->where('fulfilled_at', '<', $until)
            ->selectRaw("COALESCE(SUM(CASE WHEN method = 'payos' THEN amount_vnd ELSE 0 END), 0) AS payments, SUM(kind != 'topup') AS purchases, COALESCE(SUM(CASE WHEN method = 'tokens' THEN tokens ELSE 0 END), 0) AS spent, COALESCE(SUM(CASE WHEN kind = 'topup' THEN tokens ELSE 0 END), 0) AS topups")
            ->first();

        return array_map('intval', (array) $totals) + [
            'leads' => DB::table('commerce_tutor_requests')->where('created_at', '>=', $from)->where('created_at', '<', $until)->count(),
        ];
    }

    public function saveOffer(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'test_id' => ['required', 'integer', 'exists:tests,id'], 'listed' => ['boolean'], 'is_free' => ['boolean'],
            'lifetime_tokens' => ['required', 'integer', 'between:1,100000'],
            'first_attempt_tokens' => ['required', 'integer', 'between:1,100000'],
            'retake_tokens' => ['required', 'integer', 'between:1,100000'],
            'upgrade_discount_percent' => ['required', 'integer', 'between:0,99'],
        ]);
        $test = Test::findOrFail($data['test_id']);
        $offer = CommerceOffer::forTest($test, false) ?? new CommerceOffer;
        $offer->fill($data + ['test_family_id' => $test->test_family_id]);
        $offer->listed = $request->boolean('listed');
        $offer->is_free = $request->boolean('is_free');
        if ($offer->listed || $offer->is_free) {
            $liveTest = $this->commerce->availableTest($offer);
            $this->validateTestForCommerce($liveTest);
        }
        $offer->save();

        return back()->with('success', 'Test offer saved. Existing purchases keep their rights.');
    }

    public function savePlan(Request $request, CommercePlan $plan): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:150'], 'price_tokens' => ['required', 'integer', 'between:1,100000'], 'listed' => ['boolean']]);
        $plan->fill($data)->forceFill(['listed' => $request->boolean('listed')])->save();

        return back()->with('success', 'Plan saved. Existing orders keep their original price and delivery count.');
    }

    public function saveRelease(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m'], 'offer_ids' => ['required', 'array', 'size:2'],
            'offer_ids.*' => ['required', 'integer', 'distinct', 'exists:commerce_offers,id'],
            'replacement_offer_ids' => ['nullable', 'array', 'max:100'],
            'replacement_offer_ids.*' => ['required', 'integer', 'distinct', 'exists:commerce_offers,id'], 'published' => ['boolean'],
        ]);
        $replacements = array_values(array_diff($data['replacement_offer_ids'] ?? [], $data['offer_ids']));
        foreach (array_merge($data['offer_ids'], $replacements) as $id) {
            $offer = CommerceOffer::findOrFail($id);
            abort_if($offer->is_free, 422, 'A paid release must contain paid tests.');
            $test = $this->commerce->availableTest($offer);
            abort_unless(in_array($test->test_type, [Test::TYPE_FULL, Test::TYPE_ADAPTIVE_FULL], true), 422, 'Plan releases must contain full tests.');
            $this->validateTestForCommerce($test);
        }
        CommerceRelease::updateOrCreate(['month' => $data['month']], ['offer_ids' => array_map('intval', $data['offer_ids']), 'replacement_offer_ids' => array_map('intval', $replacements), 'published' => $request->boolean('published')]);

        return redirect()->route('commerce.admin', ['section' => 'releases', 'month' => $data['month']])
            ->with('success', 'Release saved. Pending deliveries will be retried by the scheduler.');
    }

    public function adjust(Request $request): RedirectResponse
    {
        $data = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id'], 'tokens' => ['required', 'integer', 'not_in:0', 'between:-100000,100000'], 'reason' => ['required', 'string', 'max:200']]);
        $this->commerce->adjustBalance($request->user(), User::findOrFail($data['user_id']), (int) $data['tokens'], $data['reason']);

        return back()->with('success', 'Balance adjusted and recorded in the token ledger.');
    }

    public function resolve(Request $request, CommerceOrder $order): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['retry', 'refunded'])], 'reason' => ['required', 'string', 'max:500']]);
        abort_unless(in_array($order->status, ['review', 'failed', 'pending'], true) && ! $order->fulfilled_at, 409, 'This order cannot be resolved this way.');
        DB::transaction(function () use ($request, $order, $data): void {
            $locked = CommerceOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->fulfilled_at !== null, 409);
            $locked->forceFill(['status' => $data['action'] === 'retry' ? 'pending' : 'refunded', 'review_reason' => 'Admin '.$request->user()->id.': '.$data['reason']])->save();
        });

        return back()->with('success', $data['action'] === 'retry' ? 'Order queued for verified payment reconciliation.' : 'Manual refund recorded. Complete the bank refund separately; no money was transferred by this action.');
    }

    public function updateTutor(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['new', 'contacted', 'closed'])]]);
        DB::table('commerce_tutor_requests')->where('id', $id)->update($data + ['updated_at' => now()]);

        return back()->with('success', 'Tutor request updated.');
    }

    private function buyer(Request $request): User
    {
        $user = $request->user();
        abort_unless(config('commerce.enabled') && $user && ! $user->is_guest && $user->hasVerifiedEmail(), 403);

        return $user;
    }

    private function validateTestForCommerce(Test $test): void
    {
        $structures = app(TestStructureService::class);
        try {
            $structures->validateForCommerce($test);
        } catch (ValidationException $exception) {
            session()->flash('commerce_error_links', $this->quickNavigateLinks($test, $structures->lastFailureContext()));
            throw $exception;
        }
    }

    /**
     * @param  array{kind: 'question'|'module', question_id?: ?int, is_snapshot: bool, draft_already_ready?: bool, focus?: ?string, module_id?: ?int}|null  $context
     * @return list<array{label: string, href: string}>
     */
    private function quickNavigateLinks(Test $test, ?array $context): array
    {
        $draft = $test->family?->draftTest;
        $draftTitle = ($draft && ! $draft->trashed()) ? $draft->title : $test->title;
        $isSnapshot = $context['is_snapshot'] ?? ($test->version_number !== null);
        $testLink = [
            'label' => $isSnapshot ? 'Open test to republish' : 'Open test in Test Builder',
            'href' => route('home-dashboard.index', ['test_search' => $draftTitle]).'#tests',
        ];

        if (($context['kind'] ?? null) === 'question' && ! empty($context['question_id'])) {
            $params = array_filter([
                'edit_question' => $context['question_id'],
                'focus' => $context['focus'] ?? null,
            ]);
            $editLink = [
                'label' => 'Edit Question #'.$context['question_id'],
                'href' => route('home-dashboard.index', $params).'#questions',
            ];

            if (! empty($context['draft_already_ready'])) {
                return [$testLink, $editLink];
            }

            return $isSnapshot ? [$editLink, $testLink] : [$editLink];
        }

        if (($context['kind'] ?? null) === 'module' && ! empty($context['module_id'])) {
            $modLink = [
                'label' => 'Open module in Question Bank',
                'href' => route('home-dashboard.index', ['module_id' => $context['module_id']]).'#questions',
            ];

            return $isSnapshot ? [$modLink, $testLink] : [$modLink];
        }

        return [$testLink];
    }

    private function safeReturnUrl(mixed $url): ?string
    {
        return is_string($url) && str_starts_with($trimmed = trim($url), '/checkout?')
            && strlen($trimmed) <= 500 && ! str_contains($trimmed, '://') && ! preg_match('/[\r\n\0\\\\]/', $trimmed)
            ? $trimmed
            : null;
    }
}
