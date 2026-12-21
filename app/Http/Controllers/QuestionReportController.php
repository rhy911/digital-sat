<?php

namespace App\Http\Controllers;

use App\Models\PracticeDrill;
use App\Models\Question;
use App\Models\QuestionReport;
use App\Models\User;
use App\Models\UserTest;
use App\Support\SatTaxonomy;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class QuestionReportController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if(! $user || $user->is_guest, 403);

        $validated = $request->validate([
            'question_id' => ['required', 'integer', 'exists:questions,id'],
            'user_test_id' => ['nullable', 'integer', 'required_without:practice_drill_id', 'prohibits:practice_drill_id'],
            'practice_drill_id' => ['nullable', 'integer', 'required_without:user_test_id', 'prohibits:user_test_id'],
            'category' => ['required', Rule::in(array_keys(QuestionReport::CATEGORY_LABELS))],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        $rawQuestionId = (int) $validated['question_id'];
        $userTestId = isset($validated['user_test_id']) ? (int) $validated['user_test_id'] : null;
        $practiceDrillId = isset($validated['practice_drill_id']) ? (int) $validated['practice_drill_id'] : null;

        if ($userTestId !== null) {
            $attempt = UserTest::findOrFail($userTestId);
            abort_unless(Gate::forUser($user)->allows('view', $attempt) && $attempt->status === 'completed', 403);
            abort_unless($attempt->userAnswers()->where('question_id', $rawQuestionId)->exists(), 403);
        } else {
            $drill = PracticeDrill::findOrFail($practiceDrillId);
            abort_unless((int) $drill->user_id === (int) $user->id, 403);
            $drillQuestionIds = array_map('intval', $drill->question_ids);
            abort_unless(in_array($rawQuestionId, $drillQuestionIds, true), 403);
        }

        $question = Question::withTrashed()->findOrFail($rawQuestionId);
        $targetQuestionId = $question->canonical_question_id
            && Question::whereKey($question->canonical_question_id)->exists()
            ? (int) $question->canonical_question_id
            : (int) $question->id;

        $note = $validated['note'] ?? null;

        $report = null;
        for ($attempt = 1; ; $attempt++) {
            try {
                /** @var QuestionReport $report */
                $report = DB::transaction(function () use ($user, $targetQuestionId, $userTestId, $practiceDrillId, $validated, $note): QuestionReport {
                    $record = QuestionReport::where('user_id', $user->id)
                        ->where('question_id', $targetQuestionId)
                        ->where('status', 'open')
                        ->lockForUpdate()
                        ->firstOrNew([
                            'user_id' => $user->id,
                            'question_id' => $targetQuestionId,
                            'status' => 'open',
                        ]);

                    $record->fill([
                        'user_test_id' => $userTestId,
                        'practice_drill_id' => $practiceDrillId,
                        'category' => $validated['category'],
                        'note' => $note,
                    ])->save();

                    return $record;
                });
                break;
            } catch (QueryException $e) {
                if (! in_array((string) $e->getCode(), ['23000', '40001'], true) || $attempt >= 2) {
                    throw $e;
                }
            }
        }

        $updated = ! $report->wasRecentlyCreated;

        return response()->json([
            'ok' => true,
            'updated' => $updated,
            'report_id' => $report->id,
            'message' => $updated
                ? 'Your open report for this question has been updated.'
                : 'Thanks — your report was sent privately to the content team.',
        ], $updated ? 200 : 201);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $status = in_array((string) $request->query('status', 'open'), QuestionReport::STATUSES, true)
            ? (string) $request->query('status', 'open')
            : 'open';

        $counts = $this->statusCounts($user);

        $reports = QuestionReport::visibleTo($user)
            ->where('status', $status)
            ->with([
                'reporter:id,name',
                'resolver:id,name',
                'question' => fn ($q) => $q->select(['id', 'stem', 'section_type', 'skill_domain', 'is_snapshot', 'canonical_question_id', 'deleted_at']),
            ])
            ->latest('id')
            ->limit(100)
            ->get()
            ->map(function (QuestionReport $report): array {
                $q = $report->question;
                $editableId = ($q && $q->canonical_question_id) ? (int) $q->canonical_question_id : (int) $report->question_id;
                $stemPreview = $q
                    ? Str::limit(Str::squish(strip_tags((string) $q->stem)), 150)
                    : 'Deleted question';
                $sectionLabel = $q && strtolower((string) $q->section_type) === 'math' ? 'Math' : 'Reading & Writing';

                return [
                    'id' => $report->id,
                    'question_id' => $editableId,
                    'question_deleted' => ! $q || $q->trashed(),
                    'can_edit' => (bool) ($q && ! $q->trashed() && ! $q->is_snapshot),
                    'stem_preview' => $stemPreview,
                    'section_label' => $sectionLabel,
                    'domain_label' => $q ? SatTaxonomy::domainLabel((string) ($q->skill_domain ?? 'other')) : 'Other',
                    'category_label' => QuestionReport::CATEGORY_LABELS[$report->category] ?? $report->category,
                    'note' => $report->note,
                    'status' => $report->status,
                    'source' => $report->practice_drill_id ? 'Practice Drill' : 'Score Report',
                    'reporter_name' => $report->reporter->name ?? 'Student',
                    'resolver_name' => $report->resolver?->name,
                    'created_at' => $report->created_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        return response()->json([
            'status' => $status,
            'counts' => $counts,
            'reports' => $reports,
        ]);
    }

    public function decide(Request $request, QuestionReport $questionReport): JsonResponse
    {
        $user = $request->user();
        $questionReport->loadMissing('question');

        abort_unless($questionReport->isVisibleTo($user), 403);

        $validated = $request->validate([
            'status' => ['required', Rule::in(['resolved', 'dismissed'])],
        ]);

        $questionReport->update([
            'status' => $validated['status'],
            'resolved_by' => $user->id,
            'resolved_at' => now(),
        ]);

        return response()->json([
            'ok' => true,
            'status' => $questionReport->status,
            'counts' => $this->statusCounts($user),
            'message' => $questionReport->status === 'resolved' ? 'Report marked resolved.' : 'Report dismissed.',
        ]);
    }

    /** @return array{open: int, resolved: int, dismissed: int} */
    private function statusCounts(User $user): array
    {
        $raw = QuestionReport::visibleTo($user)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'open' => (int) ($raw['open'] ?? 0),
            'resolved' => (int) ($raw['resolved'] ?? 0),
            'dismissed' => (int) ($raw['dismissed'] ?? 0),
        ];
    }
}
