<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Module;
use App\Models\Passage;
use App\Models\Question;
use App\Models\Section;
use App\Models\Test;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TestBuilderController extends Controller
{
    private const QUESTIONS_TABLE_PER_PAGE = 30;

    /**
     * Display the test data input dashboard.
     */
    public function index(): View
    {
        $qQuery = Question::visibleTo(auth()->user());
        if (auth()->user()->role === 'teacher') {
            $qQuery->where('created_by', auth()->id());
        }
        $questionsTotal = $qQuery->count();
        $questions = $qQuery
            ->select(['id', 'section_type', 'stem', 'is_pretest', 'is_complete', 'skill_domain', 'difficulty', 'created_by'])
            ->orderByDesc('id')
            ->limit(self::QUESTIONS_TABLE_PER_PAGE)
            ->get();

        $tests = $this->testsQuery(true);
        $passages = $this->passagesQuery(true);
        $allSections = $this->sectionsQuery(true);
        $allModules = $this->modulesQuery(true);
        $questionsPerPage = self::QUESTIONS_TABLE_PER_PAGE;

        return view('admin.test-builder.index', compact('tests', 'passages', 'questions', 'questionsTotal', 'questionsPerPage', 'allSections', 'allModules'));
    }

    /**
     * JSON bundle of dashboard data for client-side refresh without a full page reload.
     */
    public function snapshot(Request $request): JsonResponse
    {
        $all = $request->boolean('all') || $request->input('per_page') === 'all';
        $perPage = min(200, max(10, (int) ($request->input('per_page') ?: 100)));

        return response()->json([
            'tests' => $this->testsQuery($all, $perPage),
            'passages' => $this->passagesQuery($all, $perPage),
            'allSections' => $this->sectionsQuery($all, $perPage),
            'allModules' => $this->modulesQuery($all, $perPage),
        ]);
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     * @param Builder<TModel> $query
     * @return LengthAwarePaginator<int, TModel>
     */
    private function paginateOrAll(Builder $query, bool $all = false, int $perPage = 100): LengthAwarePaginator
    {
        if ($all) {
            $total = (clone $query)->count();
            return $query->paginate(max(1, $total));
        }

        return $query->paginate($perPage);
    }

    /** @return LengthAwarePaginator<int, Test> */
    private function testsQuery(bool $all = false, int $perPage = 100): LengthAwarePaginator
    {
        $query = Test::visibleTo(auth()->user())
            ->where('title', '!=', 'Test Preview')
            ->whereNull('tests.version_number')
            ->with([
                'creator',
                'shares.teacher',
                'sections.creator',
                'sections.modules.creator',
                'sections.modules.questions' => fn ($q) => $q->select(['questions.id', 'questions.is_pretest', 'questions.irt_b']),
            ])
            ->withCount(['userTests', 'shares'])
            ->latest();

        return $this->paginateOrAll($query, $all, $perPage);
    }

    /** @return LengthAwarePaginator<int, Section> */
    private function sectionsQuery(bool $all = false, int $perPage = 100): LengthAwarePaginator
    {
        $query = Section::visibleTo(auth()->user())
            ->whereHas('test', fn ($q) => $q->where('title', '!=', 'Test Preview')->whereNull('version_number'))
            ->with(['creator', 'test', 'modules.questions' => fn ($q) => $q->select(['questions.id', 'questions.is_pretest', 'questions.irt_b'])])
            ->latest();

        return $this->paginateOrAll($query, $all, $perPage);
    }

    /** @return LengthAwarePaginator<int, Passage> */
    private function passagesQuery(bool $all = false, int $perPage = 100): LengthAwarePaginator
    {
        $query = Passage::latest();

        return $this->paginateOrAll($query, $all, $perPage);
    }

    /** @return LengthAwarePaginator<int, Module> */
    private function modulesQuery(bool $all = false, int $perPage = 100): LengthAwarePaginator
    {
        $query = Module::visibleTo(auth()->user())
            ->whereHas('sections.test', fn ($q) => $q->where('title', '!=', 'Test Preview')->whereNull('version_number'))
            ->with(['creator', 'sections.test'])
            ->withCount('questions')
            ->latest();

        return $this->paginateOrAll($query, $all, $perPage);
    }
}
