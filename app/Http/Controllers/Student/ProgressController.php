<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\CommerceOffer;
use App\Services\ProgressChartService;
use App\Services\ProgressDossierService;
use App\Services\ProgressPdfChartService;
use App\Support\PdfDocument;
use App\Support\SatExamSchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ProgressController extends Controller
{
    public function __invoke(Request $request, ProgressDossierService $dossierService, ProgressChartService $chartService): View
    {
        $user = $request->user();

        $completedTests = $user->userTests()
            ->visibleInGuestAnalytics($user)
            ->whereHas('test', fn ($q) => $q->where('title', '!=', 'Test Preview'))
            ->with(['test', 'scoreConversionSet', 'userAnswers.question'])
            ->where('status', 'completed')
            ->excludingAbsorbedSections()
            ->orderBy('completed_at', 'desc')
            ->limit(30)
            ->get();

        $dossier = $dossierService->build($completedTests, $user->target_score);
        $charts = $chartService->buildWebCharts($dossier);

        $scoredAttempts = $completedTests->whereNotNull('total_score')->values();
        $comparableScores = $scoredAttempts;
        $showCommerceBridge = false;
        if (config('commerce.enabled') && $user->role === 'student' && ! $user->is_guest && $comparableScores->count() < 2) {
            $showCommerceBridge = CommerceOffer::hasUnownedPaidOffers($user);
        }

        return view('student.progress.index', array_merge(
            [
                'user' => $user,
                'completedTests' => $completedTests,
                'comparableScores' => $comparableScores,
                'showCommerceBridge' => $showCommerceBridge,
            ],
            $charts,
            $dossier
        ));
    }

    public function updateGoal(Request $request): JsonResponse
    {
        $today = now(SatExamSchedule::TIMEZONE)->toDateString();
        $maxDate = now(SatExamSchedule::TIMEZONE)->addYears(2)->toDateString();

        $validated = $request->validate([
            'target_score' => ['nullable', 'integer', 'min:400', 'max:1600'],
            'target_exam_date' => ['nullable', 'date_format:Y-m-d', "after_or_equal:{$today}", "before_or_equal:{$maxDate}"],
        ]);

        $user = $request->user();
        $updates = [];

        if ($request->has('target_score')) {
            $target = ($validated['target_score'] ?? null) !== null ? (int) $validated['target_score'] : null;
            if ($target !== null) {
                // Round to nearest 10
                $target = (int) (round($target / 10) * 10);
            }
            $updates['target_score'] = $target;
        }

        if ($request->has('target_exam_date')) {
            $updates['target_exam_date'] = $validated['target_exam_date'] ?? null;
        }

        if ($updates !== []) {
            $user->update($updates);
        }

        $latestScore = $user->userTests()
            ->visibleInGuestAnalytics($user)
            ->where('status', 'completed')
            ->where('attempt_type', '!=', 'section')
            ->whereNotNull('total_score')
            ->whereNotNull('score_reading_writing')
            ->whereNotNull('score_math')
            ->whereHas('test', fn ($q) => $q->where('title', '!=', 'Test Preview'))
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->value('total_score');

        $targetScore = $user->target_score !== null ? (int) $user->target_score : null;

        return response()->json([
            'success' => true,
            'target_score' => $targetScore,
            'target_exam_date' => $user->target_exam_date?->toDateString(),
            'countdown' => SatExamSchedule::countdownSummary(
                $user->target_exam_date,
                $targetScore,
                $latestScore !== null ? (int) $latestScore : null,
            ),
        ]);
    }

    public function exportPdf(
        Request $request,
        \App\Services\ProgressDossierService $dossierService,
        \App\Services\ProgressPdfChartService $pdfChartService
    ): Response
    {
        $user = $request->user();

        $attemptQuery = $user->userTests()
            ->visibleInGuestAnalytics($user)
            ->whereHas('test', fn ($q) => $q->where('title', '!=', 'Test Preview'))
            ->with(['test', 'userAnswers'])
            ->where('status', 'completed')
            ->excludingAbsorbedSections()
            ->orderBy('completed_at', 'desc');
        if (Schema::hasTable('user_test_answer_reviews')) {
            $attemptQuery->with('userAnswers.review');
        }
        $completedTests = $attemptQuery->get();

        $dossier = $dossierService->build($completedTests, $user->target_score);

        $classroomMembership = $user->classroomMemberships()
            ->where('status', 'active')
            ->with('classroom.owner')
            ->first();
        $classroom = $classroomMembership?->classroom;
        $teacher = $classroom?->owner;

        $locale = strtolower((string) $request->query('lang', 'vi')) === 'en' ? 'en' : 'vi';
        $pdfCharts = $pdfChartService->forDossier($dossier, $locale);

        $filename = sprintf(
            'progress-report-%s-%s.pdf',
            Str::slug($user->name ?: 'student'),
            now()->format('Y-m-d')
        );

        $response = PdfDocument::render(
            'pdf.progress-report',
            [
                'student' => $user,
                'teacher' => $teacher,
                'classroom' => $classroom,
                'dossier' => $dossier,
                'locale' => $locale,
                'svgTotalTrend' => $pdfCharts['svgTotalTrend'],
                'svgSectionTrend' => $pdfCharts['svgSectionTrend'],
            ],
            'portrait',
            (string) trans('pdf.progress.doc_title', [], $locale),
            (string) ($user->name ?: 'Student'),
            $locale
        )->stream($filename);

        return $response->header('Cache-Control', 'no-cache, no-store, max-age=0, must-revalidate')
            ->header('Pragma', 'no-cache')
            ->header('Expires', 'Sat, 01 Jan 2000 00:00:00 GMT');
    }
}
