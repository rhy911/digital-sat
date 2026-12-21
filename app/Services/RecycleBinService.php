<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\ClassroomAnnouncement;
use App\Models\ClassroomDocument;
use App\Models\ExamSession;
use App\Models\Module;
use App\Models\Question;
use App\Models\Section;
use App\Models\Test;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class RecycleBinService
{
    /** @var array<int, class-string<Model>> */
    private const PURGE_ORDER = [
        ExamSession::class,
        Assignment::class,
        Module::class,
        Section::class,
        Question::class,
        ClassroomAnnouncement::class,
        ClassroomDocument::class,
        Test::class,
    ];

    public function expirationDate(): Carbon
    {
        return now()->subDays((int) config('recycle_bin.retention_days', 7));
    }

    /**
     * Return deleted authoring items visible to the signed-in content owner.
     * Child rows remain listed, but are marked as requiring their deleted
     * parent to be restored first.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function itemsFor(User $user): Collection
    {
        $items = collect();

        $this->ownedOnlyTrashed(Test::class, $user)->get()->each(function (Test $test) use ($items, $user) {
            $items->push($this->itemPayload('test', $test, $test->title, 'Practice test', false, $user));
        });

        $this->ownedOnlyTrashed(Section::class, $user)->with('test')->get()->each(function (Section $section) use ($items, $user) {
            $parentDeleted = (bool) $section->test?->trashed();
            $items->push($this->itemPayload(
                'section',
                $section,
                $section->name ?: 'Untitled section',
                $parentDeleted ? 'Restore the parent test first' : 'Section',
                $parentDeleted,
                $user,
            ));
        });

        $this->ownedOnlyTrashed(Module::class, $user)->with('section.test')->get()->each(function (Module $module) use ($items, $user) {
            $parentDeleted = (bool) ($module->section?->trashed() || $module->section?->test?->trashed());
            $items->push($this->itemPayload(
                'module',
                $module,
                $module->key ?: 'Untitled module',
                $parentDeleted ? 'Restore the parent test first' : 'Module',
                $parentDeleted,
                $user,
            ));
        });

        $this->ownedOnlyTrashed(Question::class, $user)->get()->each(function (Question $question) use ($items, $user) {
            $hasDeletedParent = DB::table('module_questions')
                ->join('modules', 'modules.id', '=', 'module_questions.module_id')
                ->join('sections', 'sections.id', '=', 'modules.section_id')
                ->join('tests', 'tests.id', '=', 'sections.test_id')
                ->where('module_questions.question_id', $question->id)
                ->where(function ($query) {
                    $query->whereNotNull('modules.deleted_at')
                        ->orWhereNotNull('sections.deleted_at')
                        ->orWhereNotNull('tests.deleted_at');
                })
                ->exists();
            $items->push($this->itemPayload(
                'question',
                $question,
                strip_tags((string) $question->stem) ?: 'Untitled question',
                $hasDeletedParent ? 'Restore the parent test first' : 'Question bank item',
                $hasDeletedParent,
                $user,
            ));
        });

        return $items->sortByDesc('deleted_at')->values();
    }

    public function restoreItem(string $type, int $id, User $user): Model
    {
        return DB::transaction(function () use ($type, $id, $user) {
            return match ($type) {
                'test' => $this->restoreTest($this->ownedOnlyTrashed(Test::class, $user)->findOrFail($id)),
                'section' => $this->restoreSection($this->ownedOnlyTrashed(Section::class, $user)->findOrFail($id)),
                'module' => $this->restoreModule($this->ownedOnlyTrashed(Module::class, $user)->findOrFail($id)),
                'question' => $this->restoreQuestion($this->ownedOnlyTrashed(Question::class, $user)->findOrFail($id)),
                default => abort(404),
            };
        });
    }

    /**
     * Permanently delete one visible recycle-bin item.
     *
     * Parent content is deleted only when its trashed descendants are safe to
     * remove. Shared questions and anything referenced by student history are
     * retained rather than breaking another test or score record.
     *
     * @return array{purged:int, skipped:int, message:string}
     */
    public function permanentlyDeleteItem(string $type, int $id, User $user, bool $forceDetach = false): array
    {
        return DB::transaction(function () use ($type, $id, $user, $forceDetach) {
            $purged = match ($type) {
                'test' => $this->permanentlyDeleteTest($this->ownedOnlyTrashed(Test::class, $user)->findOrFail($id)),
                'section' => $this->permanentlyDeleteSection($this->ownedOnlyTrashed(Section::class, $user)->findOrFail($id)),
                'module' => $this->permanentlyDeleteModule($this->ownedOnlyTrashed(Module::class, $user)->findOrFail($id), $forceDetach, $user),
                'question' => $this->permanentlyDeleteQuestion($this->ownedOnlyTrashed(Question::class, $user)->findOrFail($id), $forceDetach, $user),
                default => abort(404),
            };

            return [
                'purged' => $purged,
                'skipped' => 0,
                'message' => $purged > 1
                    ? sprintf('%d related recycle-bin items permanently deleted.', $purged)
                    : 'Item permanently deleted.',
            ];
        });
    }

    /**
     * Permanently delete all visible recycle-bin items.
     *
     * The operation is best-effort: one blocked item must not prevent safe
     * unrelated items from being cleared. Remaining items include the reason
     * in the response so the UI can explain why history was preserved.
     *
     * @return array{purged:int, skipped:int, skipped_items:array<int, array{type:string,id:int,title:string,message:string,references:array<mixed>,can_force_unlink:bool}>, message:string}
     */
    public function permanentlyDeleteAll(User $user): array
    {
        $result = ['purged' => 0, 'skipped' => 0, 'skipped_items' => []];
        $items = $this->itemsFor($user);

        // Parent-first lets a successful test purge remove its child rows in
        // one transaction. Later child entries are then harmlessly absent.
        foreach (['test', 'section', 'module', 'question'] as $type) {
            foreach ($items->where('type', $type) as $item) {
                try {
                    $deleted = $this->permanentlyDeleteItem($type, (int) $item['id'], $user);
                    $result['purged'] += $deleted['purged'];
                } catch (ModelNotFoundException) {
                    // A parent purge already removed this child.
                } catch (RecycleBinBlockedException $e) {
                    $result['skipped']++;
                    $result['skipped_items'][] = [
                        'type' => $type,
                        'id' => (int) $item['id'],
                        'title' => (string) $item['title'],
                        'message' => $e->getMessage(),
                        'references' => $e->references,
                        'can_force_unlink' => $this->canForceUnlinkReferences($e->references),
                    ];
                } catch (ValidationException $e) {
                    $result['skipped']++;
                    $result['skipped_items'][] = [
                        'type' => $type,
                        'id' => (int) $item['id'],
                        'title' => (string) $item['title'],
                        'message' => collect($e->errors())->flatten()->first() ?: $e->getMessage(),
                        'references' => [],
                        'can_force_unlink' => false,
                    ];
                }
            }
        }

        $result['message'] = $result['skipped'] > 0
            ? sprintf('%d item(s) permanently deleted; %d kept because they are still referenced.', $result['purged'], $result['skipped'])
            : sprintf('%d recycle-bin item(s) permanently deleted.', $result['purged']);

        return $result;
    }

    /**
     * @param  array<int, array{can_unlink?:bool}>  $references
     */
    public function canForceUnlinkReferences(array $references): bool
    {
        return $references !== []
            && collect($references)->every(fn (array $reference): bool => (bool) ($reference['can_unlink'] ?? false));
    }

    public function titleForTrashed(string $type, int $id): ?string
    {
        return match ($type) {
            'test' => Test::withTrashed()->find($id)?->title,
            'section' => Section::withTrashed()->find($id)?->name ?: null,
            'module' => Module::withTrashed()->find($id)?->key ?: null,
            'question' => ($stem = Question::withTrashed()->find($id)?->stem) ? strip_tags((string) $stem) : null,
            default => null,
        };
    }

    /**
     * Compute structured permanent-delete blockers for a trashed authoring item.
     *
     * @return array<int, array{code:string, type:string, count:int, action:string, items:array<int, string>, resolvable:bool, can_unlink:bool, tab:?string}>
     */
    public function blockersFor(string $type, Model $model, ?User $user = null): array
    {
        return match ($type) {
            'test' => $model instanceof Test ? $this->testBlockers($model) : [],
            'section' => $model instanceof Section ? $this->sectionBlockers($model) : [],
            'module' => $model instanceof Module ? $this->moduleBlockers($model, $user) : [],
            'question' => $model instanceof Question ? $this->questionBlockers($model, $user) : [],
            default => [],
        };
    }

    /**
     * @param  array<int, string>  $items
     * @return array{code:string, type:string, count:int, action:string, items:array<int, string>, resolvable:bool, can_unlink:bool, tab:?string}
     */
    private function blocker(
        string $code,
        string $type,
        int $count,
        string $action,
        array $items = [],
        bool $resolvable = false,
        bool $canUnlink = false,
        ?string $tab = null,
    ): array {
        return [
            'code' => $code,
            'type' => $type,
            'count' => $count,
            'items' => $items,
            'action' => $action,
            'resolvable' => $resolvable,
            'can_unlink' => $canUnlink,
            'tab' => $tab,
        ];
    }

    private function isProtectedTest(?Test $test): bool
    {
        return $test !== null && ($test->hasImmutableContent() || $test->status === 'archived');
    }

    private function isForeignSection(Section $section, ?User $user): bool
    {
        if ($user === null || $user->role === 'admin') {
            return false;
        }

        $ownerId = $section->created_by ?? $section->test?->created_by;
        if ((int) $ownerId !== (int) $user->id) {
            return true;
        }

        return $section->test !== null && (int) $section->test->created_by !== (int) $user->id;
    }

    /**
     * @return Collection<int, Test>
     */
    private function linkedTestsForModule(Module $module): Collection
    {
        return collect([$module->section])
            ->merge($module->sections)
            ->filter()
            ->map(fn (Section $section): ?Test => $section->test)
            ->filter()
            ->unique('id')
            ->values();
    }

    private function isForeignModule(Module $module, ?User $user): bool
    {
        if ($user === null || $user->role === 'admin') {
            return false;
        }

        $ownerId = $module->created_by ?? $module->section->created_by ?? $module->section?->test?->created_by;
        if ((int) $ownerId !== (int) $user->id) {
            return true;
        }

        return collect([$module->section])
            ->merge($module->sections)
            ->filter()
            ->contains(fn (Section $section): bool => $this->isForeignSection($section, $user));
    }

    /**
     * @param  array<int, string>  $labels
     * @return array<int, string>
     */
    private function capLabels(array $labels, int $limit = 5): array
    {
        $labels = array_values(array_filter(array_map('trim', $labels), fn (string $label) => $label !== ''));
        if (count($labels) <= $limit) {
            return $labels;
        }

        $shown = array_slice($labels, 0, $limit);
        $shown[] = sprintf('+%d more', count($labels) - $limit);

        return $shown;
    }

    /**
     * @return array<int, array{code:string, type:string, count:int, action:string, items:array<int, string>, resolvable:bool, can_unlink:bool, tab:?string}>
     */
    private function testBlockers(Test $test): array
    {
        $blockers = [];

        $attemptCount = DB::table('user_tests')->where('test_id', $test->id)->count();
        if ($attemptCount > 0) {
            $blockers[] = $this->blocker('student_history', 'Student attempts', $attemptCount, 'Keep this test to preserve score history.');
        }

        $offers = DB::table('commerce_offers')->where('test_id', $test->id)->get(['id']);
        if ($offers->isNotEmpty()) {
            $blockers[] = $this->blocker(
                'commerce_offer',
                'Store offers',
                $offers->count(),
                'Unlist the store offer instead; commerce tests must be retained.',
                $this->capLabels($offers->map(fn ($offer) => sprintf('Offer #%d', $offer->id))->all()),
            );
        }

        $activeAssignments = DB::table('assignments')
            ->where('test_id', $test->id)
            ->whereNull('deleted_at')
            ->get(['id', 'title']);
        if ($activeAssignments->isNotEmpty()) {
            $blockers[] = $this->blocker(
                'active_assignments',
                'Active assignments',
                $activeAssignments->count(),
                'Remove these assignments in Classes before deleting this test.',
                $this->capLabels($activeAssignments->map(
                    fn ($assignment) => sprintf('#%d %s', $assignment->id, $assignment->title ?: 'Untitled assignment')
                )->all()),
                true,
            );
        }

        $sectionIds = Section::withTrashed()->where('test_id', $test->id)->pluck('id');
        $activeSections = Section::withTrashed()->whereIn('id', $sectionIds)->whereNull('deleted_at')->get(['id', 'name']);
        if ($activeSections->isNotEmpty()) {
            $blockers[] = $this->blocker(
                'active_children',
                'Active sections',
                $activeSections->count(),
                'Delete these active sections in the Sections tab first.',
                $this->capLabels($activeSections->map(fn (Section $section) => $section->name ?: "Section #{$section->id}")->all()),
                true,
                false,
                'sections',
            );
        }

        $activeModules = Module::withTrashed()->whereIn('section_id', $sectionIds)->whereNull('deleted_at')->get(['id', 'key']);
        if ($activeModules->isNotEmpty()) {
            $blockers[] = $this->blocker(
                'active_children',
                'Active modules',
                $activeModules->count(),
                'Delete these active modules in the Modules tab first.',
                $this->capLabels($activeModules->map(fn (Module $module) => $module->key ?: "Module #{$module->id}")->all()),
                true,
                false,
                'modules',
            );
        }

        return $blockers;
    }

    /**
     * @return array<int, array{code:string, type:string, count:int, action:string, items:array<int, string>, resolvable:bool, can_unlink:bool, tab:?string}>
     */
    private function sectionBlockers(Section $section): array
    {
        $blockers = [];

        $attemptCount = DB::table('user_tests')->where('test_id', $section->test_id)->count();
        if ($attemptCount > 0) {
            $blockers[] = $this->blocker('student_history', 'Student attempts', $attemptCount, 'Keep this section to preserve score history.');
        }

        $activeModules = Module::withTrashed()->where('section_id', $section->id)->whereNull('deleted_at')->get(['id', 'key']);
        if ($activeModules->isNotEmpty()) {
            $blockers[] = $this->blocker(
                'active_children',
                'Active modules',
                $activeModules->count(),
                'Delete these active modules in the Modules tab first.',
                $this->capLabels($activeModules->map(fn (Module $module) => $module->key ?: "Module #{$module->id}")->all()),
                true,
                false,
                'modules',
            );
        }

        return $blockers;
    }

    /**
     * @return Collection<int, Section>
     */
    private function activeSectionsForModule(Module $module): Collection
    {
        $pivotSectionIds = DB::table('section_modules')
            ->join('sections', 'sections.id', '=', 'section_modules.section_id')
            ->where('section_modules.module_id', $module->id)
            ->whereNull('sections.deleted_at')
            ->pluck('sections.id');

        $ids = $pivotSectionIds
            ->when($module->section_id !== null, fn (Collection $col) => $col->push((int) $module->section_id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        return Section::query()
            ->with('test')
            ->whereIn('id', $ids)
            ->whereNull('deleted_at')
            ->get();
    }

    /**
     * @return array<int, array{code:string, type:string, count:int, action:string, items:array<int, string>, resolvable:bool, can_unlink:bool, tab:?string}>
     */
    private function moduleBlockers(Module $module, ?User $user = null): array
    {
        $blockers = [];
        $activeSections = $this->activeSectionsForModule($module);
        $answerCount = DB::table('user_test_answers')->where('module_id', $module->id)->count();
        $submissionCount = DB::table('user_test_module_submissions')->where('module_id', $module->id)->count();
        $hasProtectedTest = $activeSections->contains(fn (Section $section): bool => $this->isProtectedTest($section->test));
        $hasForeignOwner = $activeSections->contains(fn (Section $section): bool => $this->isForeignSection($section, $user));

        if ($activeSections->isNotEmpty()) {
            $canUnlink = ! $hasProtectedTest && ! $hasForeignOwner && $answerCount === 0 && $submissionCount === 0;
            $labels = $activeSections->map(function (Section $section) use ($user): string {
                if ($this->isForeignSection($section, $user)) {
                    return "Another teacher's section";
                }

                $name = $section->name ?: "Section #{$section->id}";
                $testTitle = $section->test?->title;

                return $testTitle ? sprintf('%s (%s)', $name, $testTitle) : $name;
            })->all();

            $action = match (true) {
                $canUnlink => 'Click "Unlink & delete" to detach this deleted module and remove it permanently. Active sections will not be affected.',
                $hasProtectedTest => 'A published, immutable, or archived test still links to this module, so it must be retained.',
                $hasForeignOwner => 'Another teacher still uses this module, so you cannot unlink it.',
                default => 'Student history still references this module, so it must be retained.',
            };

            $blockers[] = $this->blocker(
                'active_section_link',
                'Active sections',
                $activeSections->count(),
                $action,
                $this->capLabels($labels),
                $canUnlink,
                $canUnlink,
                'sections',
            );
        }

        if ($answerCount > 0) {
            $blockers[] = $this->blocker('student_history', 'Student answers', $answerCount, 'Keep this module to preserve submitted answers.');
        }

        if ($submissionCount > 0) {
            $blockers[] = $this->blocker('student_history', 'Module submissions', $submissionCount, 'Keep this module to preserve submission history.');
        }

        return $blockers;
    }

    /**
     * @return Collection<int, Module>
     */
    private function activeModulesForQuestion(Question $question): Collection
    {
        $ids = DB::table('module_questions')
            ->join('modules', 'modules.id', '=', 'module_questions.module_id')
            ->where('module_questions.question_id', $question->id)
            ->whereNull('modules.deleted_at')
            ->pluck('modules.id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        return Module::query()
            ->with(['section.test', 'sections.test'])
            ->whereIn('id', $ids)
            ->whereNull('deleted_at')
            ->get();
    }

    /**
     * @return array<int, array{code:string, type:string, count:int, action:string, items:array<int, string>, resolvable:bool, can_unlink:bool, tab:?string}>
     */
    private function questionBlockers(Question $question, ?User $user = null): array
    {
        $blockers = [];
        $activeModules = $this->activeModulesForQuestion($question);
        $answerCount = DB::table('user_test_answers')->where('question_id', $question->id)->count();
        $hasProtectedTest = $activeModules->contains(
            fn (Module $module): bool => $this->linkedTestsForModule($module)->contains(
                fn (Test $test): bool => $this->isProtectedTest($test)
            )
        );
        $hasForeignOwner = $activeModules->contains(fn (Module $module): bool => $this->isForeignModule($module, $user));

        if ($activeModules->isNotEmpty()) {
            $canUnlink = ! $hasProtectedTest && ! $hasForeignOwner && $answerCount === 0;
            $labels = $activeModules->map(function (Module $module) use ($user): string {
                if ($this->isForeignModule($module, $user)) {
                    return "Another teacher's module";
                }

                $key = $module->key ?: "Module #{$module->id}";
                $testTitle = $module->section->test->title ?? $this->linkedTestsForModule($module)->first()?->title;

                return $testTitle ? sprintf('%s (%s)', $key, $testTitle) : $key;
            })->all();

            $action = match (true) {
                $canUnlink => 'Click "Unlink & delete" to detach this deleted question from active draft module(s) and remove it permanently.',
                $hasProtectedTest => 'A published, immutable, or archived test still uses this question, so it must be retained.',
                $hasForeignOwner => 'Another teacher still uses this question, so you cannot unlink it.',
                default => 'Student answers still reference this question, so it must be retained.',
            };

            $blockers[] = $this->blocker(
                'active_module_link',
                'Active modules',
                $activeModules->count(),
                $action,
                $this->capLabels($labels),
                $canUnlink,
                $canUnlink,
                'modules',
            );
        }

        if ($answerCount > 0) {
            $blockers[] = $this->blocker('student_history', 'Student answers', $answerCount, 'Keep this question to preserve submitted answers.');
        }

        return $blockers;
    }

    /**
     * @param  array<int, array{resolvable?:bool, can_unlink?:bool}>  $blockers
     */
    private function deleteStatusFor(array $blockers): string
    {
        if ($blockers === []) {
            return 'ready';
        }
        if ($this->canForceUnlinkReferences($blockers)) {
            return 'unlink_required';
        }
        foreach ($blockers as $blocker) {
            if (! ($blocker['resolvable'] ?? false)) {
                return 'protected';
            }
        }

        return 'action_required';
    }

    /**
     * @template T of Test|Section|Module|Question
     *
     * @param  class-string<T>  $modelClass
     * @return Builder<T>
     */
    private function ownedOnlyTrashed(string $modelClass, User $user): Builder
    {
        /** @var Builder<T> $query */
        $query = $modelClass::onlyTrashed();

        if ($user->role !== 'admin') {
            $query->where('created_by', $user->id);
        }

        return $query;
    }

    /** @return array<string, mixed> */
    private function itemPayload(string $type, Model $model, string $title, string $subtitle, bool $parentDeleted = false, ?User $user = null): array
    {
        $deletedAt = Carbon::parse($model->getAttribute('deleted_at'));
        $expiresAt = $deletedAt->copy()->addDays((int) config('recycle_bin.retention_days', 7));
        $blockers = $this->blockersFor($type, $model, $user);

        return [
            'type' => $type,
            'id' => (int) $model->getKey(),
            'title' => $title,
            'subtitle' => $subtitle,
            'deleted_at' => $deletedAt->toIso8601String(),
            'expires_at' => $expiresAt->toIso8601String(),
            'days_left' => max(0, (int) ceil(now()->diffInSeconds($expiresAt, false) / 86400)),
            'parent_deleted' => $parentDeleted,
            'blockers' => $blockers,
            'can_delete' => $blockers === [],
            'can_force_unlink' => $this->canForceUnlinkReferences($blockers),
            'delete_status' => $this->deleteStatusFor($blockers),
        ];
    }

    private function restoreTest(Test $test): Test
    {
        $batchId = $test->deletion_batch_id;
        $test->deletion_batch_id = null;
        $test->restore();

        if ($batchId !== null) {
            $sectionIds = Section::withTrashed()->where('test_id', $test->id)
                ->where('deletion_batch_id', $batchId)->pluck('id');
            if ($sectionIds->isNotEmpty()) {
                Section::withTrashed()->whereIn('id', $sectionIds)->restore();
                Section::whereIn('id', $sectionIds)->update(['deletion_batch_id' => null]);
            }

            $moduleIds = Module::withTrashed()->whereIn('section_id', $sectionIds)
                ->where('deletion_batch_id', $batchId)->pluck('id');
            if ($moduleIds->isNotEmpty()) {
                Module::withTrashed()->whereIn('id', $moduleIds)->restore();
                Module::whereIn('id', $moduleIds)->update(['deletion_batch_id' => null]);
            }

            $questionIds = DB::table('module_questions')->whereIn('module_id', $moduleIds)->pluck('question_id');
            $targetQuestionIds = Question::withTrashed()->whereIn('id', $questionIds)
                ->where('deletion_batch_id', $batchId)->pluck('id');
            if ($targetQuestionIds->isNotEmpty()) {
                Question::withTrashed()->whereIn('id', $targetQuestionIds)->restore();
                Question::whereIn('id', $targetQuestionIds)->update(['deletion_batch_id' => null]);
            }
        }

        $test->refreshTotalDuration();

        return $test->fresh('sections.modules.questions');
    }

    private function restoreSection(Section $section): Section
    {
        $test = Test::withTrashed()->find($section->test_id);
        if ($test?->trashed()) {
            throw ValidationException::withMessages(['item' => 'Restore the parent test before restoring this section.']);
        }

        $batchId = $section->deletion_batch_id;
        $section->deletion_batch_id = null;
        $section->restore();

        if ($batchId !== null) {
            $moduleIds = Module::withTrashed()->where('section_id', $section->id)
                ->where('deletion_batch_id', $batchId)->pluck('id');
            if ($moduleIds->isNotEmpty()) {
                Module::withTrashed()->whereIn('id', $moduleIds)->restore();
                Module::whereIn('id', $moduleIds)->update(['deletion_batch_id' => null]);
            }

            $questionIds = DB::table('module_questions')->whereIn('module_id', $moduleIds)->pluck('question_id');
            $targetQuestionIds = Question::withTrashed()->whereIn('id', $questionIds)
                ->where('deletion_batch_id', $batchId)->pluck('id');
            if ($targetQuestionIds->isNotEmpty()) {
                Question::withTrashed()->whereIn('id', $targetQuestionIds)->restore();
                Question::whereIn('id', $targetQuestionIds)->update(['deletion_batch_id' => null]);
            }
        }

        Test::find($test?->id)?->refreshTotalDuration();

        return $section->fresh('modules.questions');
    }

    private function restoreModule(Module $module): Module
    {
        $section = $module->section()->withTrashed()->first();
        $test = $section ? Test::withTrashed()->find($section->test_id) : null;
        if ($section?->trashed() || $test?->trashed()) {
            throw ValidationException::withMessages(['item' => 'Restore the parent test before restoring this module.']);
        }

        $batchId = $module->deletion_batch_id;
        $module->deletion_batch_id = null;
        $module->restore();

        if ($batchId !== null) {
            $questionIds = DB::table('module_questions')->where('module_id', $module->id)->pluck('question_id');
            $targetQuestionIds = Question::withTrashed()->whereIn('id', $questionIds)
                ->where('deletion_batch_id', $batchId)->pluck('id');
            if ($targetQuestionIds->isNotEmpty()) {
                Question::withTrashed()->whereIn('id', $targetQuestionIds)->restore();
                Question::whereIn('id', $targetQuestionIds)->update(['deletion_batch_id' => null]);
            }
        }

        Test::find($test?->id)?->refreshTotalDuration();

        return $module->fresh('questions');
    }

    private function restoreQuestion(Question $question): Question
    {
        $hasDeletedParent = DB::table('module_questions')
            ->join('modules', 'modules.id', '=', 'module_questions.module_id')
            ->join('sections', 'sections.id', '=', 'modules.section_id')
            ->join('tests', 'tests.id', '=', 'sections.test_id')
            ->where('module_questions.question_id', $question->id)
            ->where(function ($query) {
                $query->whereNotNull('modules.deleted_at')
                    ->orWhereNotNull('sections.deleted_at')
                    ->orWhereNotNull('tests.deleted_at');
            })
            ->exists();

        if ($hasDeletedParent) {
            throw ValidationException::withMessages(['item' => 'Restore the parent test before restoring this question.']);
        }

        $question->restore();

        return $question->fresh();
    }

    /**
     * @param  array<int, array{code?:string, type:string, count:int, action:string, items?:array<int, string>, resolvable?:bool, can_unlink?:bool, tab?:?string}>  $references
     */
    private function blocked(string $message, array $references): never
    {
        throw new RecycleBinBlockedException($message, $references);
    }

    private function permanentlyDeleteTest(Test $test): int
    {
        $blockers = $this->testBlockers($test);
        if ($blockers !== []) {
            $codes = array_column($blockers, 'code');
            $message = match (true) {
                in_array('student_history', $codes, true) => 'Student attempts still reference this test.',
                in_array('commerce_offer', $codes, true) => 'Store offers still reference this test.',
                in_array('active_assignments', $codes, true) => 'Active assignments still reference this test.',
                default => 'Active test content still exists.',
            };
            $this->blocked($message, $blockers);
        }

        $sectionIds = Section::withTrashed()->where('test_id', $test->id)->pluck('id');
        $purged = 0;
        $moduleIds = Module::withTrashed()->whereIn('section_id', $sectionIds)->pluck('id');
        foreach (Module::withTrashed()->whereIn('id', $moduleIds)->get() as $module) {
            $purged += $this->permanentlyDeleteModule($module);
        }

        $purged += (int) Section::withTrashed()->whereIn('id', $sectionIds)->forceDelete();
        $purged += $this->forceDeleteDeletedAssignmentsForTest($test->id);
        $purged += (int) $test->forceDelete();

        return $purged;
    }

    private function permanentlyDeleteSection(Section $section): int
    {
        $blockers = $this->sectionBlockers($section);
        if ($blockers !== []) {
            $codes = array_column($blockers, 'code');
            $message = in_array('student_history', $codes, true)
                ? 'Student attempts still reference this test.'
                : 'Active modules still use this section.';
            $this->blocked($message, $blockers);
        }

        $modules = Module::withTrashed()->where('section_id', $section->id)->get();
        $purged = 0;
        foreach ($modules as $module) {
            $purged += $this->permanentlyDeleteModule($module);
        }

        $purged += (int) $section->forceDelete();

        return $purged;
    }

    private function permanentlyDeleteModule(Module $module, bool $forceDetach = false, ?User $user = null): int
    {
        $blockers = $this->moduleBlockers($module, $user);
        if ($blockers !== []) {
            if ($forceDetach && $this->canForceUnlinkReferences($blockers)) {
                DB::table('section_modules')->where('module_id', $module->id)->delete();
            } else {
                $codes = array_column($blockers, 'code');
                $message = in_array('active_section_link', $codes, true)
                    ? 'An active section still uses this module.'
                    : 'Student history still references this module.';
                $this->blocked($message, $blockers);
            }
        }

        $questionIds = DB::table('module_questions')->where('module_id', $module->id)->pluck('question_id');
        DB::table('module_questions')->where('module_id', $module->id)->delete();
        $purged = (int) $module->forceDelete();

        foreach ($questionIds as $questionId) {
            $question = Question::withTrashed()->find($questionId);
            if (! $question || DB::table('module_questions')->where('question_id', $questionId)->exists()) {
                continue;
            }

            if (DB::table('user_test_answers')->where('question_id', $questionId)->exists()) {
                continue;
            }

            $purged += (int) $question->forceDelete();
        }

        return $purged;
    }

    private function permanentlyDeleteQuestion(Question $question, bool $forceDetach = false, ?User $user = null): int
    {
        $blockers = $this->questionBlockers($question, $user);
        if ($blockers !== []) {
            if ($forceDetach && $this->canForceUnlinkReferences($blockers)) {
                DB::table('module_questions')->where('question_id', $question->id)->delete();
            } else {
                $codes = array_column($blockers, 'code');
                $message = in_array('active_module_link', $codes, true)
                    ? 'An active module still uses this question.'
                    : 'Student history still references this question.';
                $this->blocked($message, $blockers);
            }
        }

        return (int) $question->forceDelete();
    }

    private function forceDeleteDeletedAssignmentsForTest(int $testId): int
    {
        $assignmentIds = DB::table('assignments')
            ->where('test_id', $testId)
            ->whereNotNull('deleted_at')
            ->pluck('id');

        if ($assignmentIds->isEmpty()) {
            return 0;
        }

        // Test attempts were checked before this helper runs. Remove join rows
        // first because assignment_recipients restricts assignment deletion.
        DB::table('assignment_recipients')->whereIn('assignment_id', $assignmentIds)->delete();

        return (int) Assignment::withTrashed()->whereIn('id', $assignmentIds)->forceDelete();
    }

    /**
     * Permanently remove expired soft-deleted content.
     *
     * Shared questions and rows still needed by historical attempts are
     * deliberately retained; a later purge can remove them after references
     * disappear.
     *
     * @return array{purged:int, skipped:int}
     */
    public function purgeExpired(): array
    {
        $purged = 0;
        $skipped = 0;
        $cutoff = $this->expirationDate();

        foreach (self::PURGE_ORDER as $modelClass) {
            $modelClass::onlyTrashed()
                ->where('deleted_at', '<=', $cutoff)
                ->orderBy('id')
                ->chunkById(100, function ($models) use ($modelClass, &$purged, &$skipped) {
                    foreach ($models as $model) {
                        if ($modelClass === Question::class && $this->questionIsStillReferenced($model->id)) {
                            $skipped++;

                            continue;
                        }

                        if ($modelClass === Assignment::class && DB::table('user_tests')->where('assignment_id', $model->id)->exists()) {
                            $skipped++;

                            continue;
                        }

                        if ($modelClass === Test::class) {
                            if (DB::table('user_tests')->where('test_id', $model->id)->exists()
                                || DB::table('commerce_offers')->where('test_id', $model->id)->exists()
                                || DB::table('assignments')->where('test_id', $model->id)->whereNull('deleted_at')->exists()) {
                                $skipped++;

                                continue;
                            }
                            $sectionIds = Section::withTrashed()->where('test_id', $model->id)->pluck('id');
                            if (Section::withTrashed()->whereIn('id', $sectionIds)->whereNull('deleted_at')->exists()
                                || Module::withTrashed()->whereIn('section_id', $sectionIds)->whereNull('deleted_at')->exists()) {
                                $skipped++;

                                continue;
                            }
                        }

                        if ($modelClass === Section::class) {
                            if (DB::table('user_tests')->where('test_id', $model->test_id)->exists()
                                || Module::withTrashed()->where('section_id', $model->id)->whereNull('deleted_at')->exists()) {
                                $skipped++;

                                continue;
                            }
                        }

                        if ($modelClass === Module::class) {
                            $hasActiveSection = ($model->section_id && Section::whereKey($model->section_id)->whereNull('deleted_at')->exists())
                                || DB::table('section_modules')->join('sections', 'sections.id', '=', 'section_modules.section_id')
                                    ->where('section_modules.module_id', $model->id)->whereNull('sections.deleted_at')->exists();
                            if ($hasActiveSection
                                || DB::table('user_test_answers')->where('module_id', $model->id)->exists()
                                || DB::table('user_test_module_submissions')->where('module_id', $model->id)->exists()) {
                                $skipped++;

                                continue;
                            }
                        }

                        try {
                            $file = $model instanceof ClassroomDocument && $model->isFile() && $model->disk && $model->path
                                ? [$model->disk, $model->path]
                                : null;

                            DB::transaction(function () use ($model, $modelClass) {
                                if ($modelClass === Assignment::class) {
                                    DB::table('assignment_recipients')->where('assignment_id', $model->id)->delete();
                                }
                                $model->forceDelete();
                            });

                            if ($file) {
                                Storage::disk($file[0])->delete($file[1]);
                            }
                            $purged++;
                        } catch (\Throwable $e) {
                            $skipped++;
                            Log::warning('Recycle bin item could not be purged yet.', [
                                'model' => $model::class,
                                'id' => $model->getKey(),
                                'exception' => $e,
                            ]);
                        }
                    }
                });
        }

        return compact('purged', 'skipped');
    }

    private function questionIsStillReferenced(int $questionId): bool
    {
        return DB::table('module_questions')->where('question_id', $questionId)->exists()
            || DB::table('user_test_answers')->where('question_id', $questionId)->exists();
    }

    /**
     * Clean up superseded versions older than 7 days that have no protected references.
     *
     * @return array{purged: int, skipped: int, skipped_reasons: array<int, array{test_id: int, title: string, version: mixed, reason: string}>}
     */
    public function cleanupSupersededVersions(bool $dryRun = false, int $limit = 50): array
    {
        $cutoff = now()->subDays(7);
        $protectedTrialUlids = array_values(array_filter([
            config('public_trial.source_test_ulid'),
            config('public_trial.tests.reading_writing'),
            config('public_trial.tests.math'),
            config('public_trial.tests.full'),
        ]));

        $candidatesQuery = Test::whereNotNull('version_number')
            ->whereNotNull('superseded_at')
            ->where('superseded_at', '<=', $cutoff)
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('user_tests')
                    ->whereColumn('user_tests.test_id', 'tests.id');
            })
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('assignments')
                    ->whereColumn('assignments.test_id', 'tests.id');
            })
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('exam_sessions')
                    ->whereColumn('exam_sessions.test_id', 'tests.id');
            })
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('classroom_tests')
                    ->whereColumn('classroom_tests.test_id', 'tests.id');
            })
            ->where(function ($q) {
                $q->whereNull('test_family_id')
                    ->orWhereDoesntHave('family', function ($f) {
                        $f->whereColumn('test_families.current_published_test_id', 'tests.id')
                            ->orWhereColumn('test_families.draft_test_id', 'tests.id');
                    });
            });

        if (! empty($protectedTrialUlids)) {
            $candidatesQuery->whereNotIn('ulid', $protectedTrialUlids);
        }

        $candidates = $candidatesQuery->with('family')
            ->orderBy('superseded_at')
            ->limit($limit)
            ->get();

        $purged = 0;
        $skipped = 0;
        $skippedReasons = [];

        foreach ($candidates as $test) {
            if (\App\Models\CommerceOffer::protects($test)) {
                $skipped++;
                $skippedReasons[] = ['test_id' => $test->id, 'title' => $test->title, 'version' => $test->version_number, 'reason' => 'Retained for commerce access.'];

                continue;
            }
            if (in_array($test->ulid, $protectedTrialUlids, true)) {
                $skipped++;
                $skippedReasons[] = [
                    'test_id' => $test->id,
                    'title' => $test->title,
                    'version' => $test->version_number,
                    'reason' => 'Test is configured as a public trial entrypoint.',
                ];

                continue;
            }

            if ($test->family && $test->family->current_published_test_id === $test->id) {
                $skipped++;
                $skippedReasons[] = [
                    'test_id' => $test->id,
                    'title' => $test->title,
                    'version' => $test->version_number,
                    'reason' => 'Test is currently the active published version for its family.',
                ];

                continue;
            }

            if ($test->family && $test->family->draft_test_id === $test->id) {
                $skipped++;
                $skippedReasons[] = [
                    'test_id' => $test->id,
                    'title' => $test->title,
                    'version' => $test->version_number,
                    'reason' => 'Test is marked as family draft.',
                ];

                continue;
            }

            $attemptCount = DB::table('user_tests')->where('test_id', $test->id)->count();
            if ($attemptCount > 0) {
                $skipped++;
                $skippedReasons[] = [
                    'test_id' => $test->id,
                    'title' => $test->title,
                    'version' => $test->version_number,
                    'reason' => "Referenced by {$attemptCount} student attempt(s).",
                ];

                continue;
            }

            $assignmentCount = DB::table('assignments')->where('test_id', $test->id)->count();
            if ($assignmentCount > 0) {
                $skipped++;
                $skippedReasons[] = [
                    'test_id' => $test->id,
                    'title' => $test->title,
                    'version' => $test->version_number,
                    'reason' => "Referenced by {$assignmentCount} assignment(s).",
                ];

                continue;
            }

            $sessionCount = DB::table('exam_sessions')->where('test_id', $test->id)->count();
            if ($sessionCount > 0) {
                $skipped++;
                $skippedReasons[] = [
                    'test_id' => $test->id,
                    'title' => $test->title,
                    'version' => $test->version_number,
                    'reason' => "Referenced by {$sessionCount} exam session(s).",
                ];

                continue;
            }

            if (! $dryRun) {
                $deleted = false;
                DB::transaction(function () use ($test, &$deleted, &$skipped, $protectedTrialUlids) {
                    $lockedTest = Test::where('id', $test->id)->lockForUpdate()->first();
                    if (! $lockedTest || ! $lockedTest->superseded_at) {
                        return;
                    }
                    if (\App\Models\CommerceOffer::protects($lockedTest)) {
                        $skipped++;

                        return;
                    }

                    if (in_array($lockedTest->ulid, $protectedTrialUlids, true)) {
                        $skipped++;

                        return;
                    }

                    if ($lockedTest->family && (
                        $lockedTest->family->current_published_test_id === $lockedTest->id ||
                        $lockedTest->family->draft_test_id === $lockedTest->id
                    )) {
                        $skipped++;

                        return;
                    }

                    if (DB::table('user_tests')->where('test_id', $lockedTest->id)->lockForUpdate()->exists() ||
                        DB::table('assignments')->where('test_id', $lockedTest->id)->lockForUpdate()->exists() ||
                        DB::table('exam_sessions')->where('test_id', $lockedTest->id)->lockForUpdate()->exists() ||
                        DB::table('classroom_tests')->where('test_id', $lockedTest->id)->lockForUpdate()->exists()) {
                        $skipped++;

                        return;
                    }

                    $conversionSetIds = DB::table('score_conversion_sets')->where('test_id', $lockedTest->id)->pluck('id');
                    if ($conversionSetIds->isNotEmpty()) {
                        DB::table('score_conversions')->whereIn('score_conversion_set_id', $conversionSetIds)->delete();
                        DB::table('score_conversion_sets')->whereIn('id', $conversionSetIds)->delete();
                    }

                    $sectionIds = DB::table('sections')->where('test_id', $lockedTest->id)->pluck('id');
                    $attachedModuleIds = DB::table('section_modules')
                        ->whereIn('section_id', $sectionIds)
                        ->pluck('module_id')
                        ->concat(DB::table('modules')->whereIn('section_id', $sectionIds)->pluck('id'))
                        ->unique();

                    if ($attachedModuleIds->isNotEmpty()) {
                        DB::table('section_modules')->whereIn('section_id', $sectionIds)->delete();

                        foreach ($attachedModuleIds as $modId) {
                            $otherSectionId = DB::table('section_modules')
                                ->where('module_id', $modId)
                                ->value('section_id');

                            $mod = Module::withTrashed()->find($modId);
                            if (! $mod) {
                                continue;
                            }

                            $isAttachedElsewhere = $otherSectionId !== null
                                || (! in_array($mod->section_id, $sectionIds->all()) && Section::where('id', $mod->section_id)->exists());

                            if ($isAttachedElsewhere) {
                                if (in_array($mod->section_id, $sectionIds->all()) && $otherSectionId !== null) {
                                    $mod->update(['section_id' => $otherSectionId]);
                                }

                                continue;
                            }

                            if (DB::table('user_test_module_submissions')->where('module_id', $modId)->exists()
                                || DB::table('user_test_answers')->where('module_id', $modId)->exists()) {
                                continue;
                            }

                            $snapshotQuestionIds = DB::table('module_questions')
                                ->where('module_id', $modId)
                                ->pluck('question_id');

                            DB::table('module_questions')->where('module_id', $modId)->delete();

                            foreach ($snapshotQuestionIds as $qId) {
                                // Preserve shared snapshot rows if still referenced by another module or student attempt
                                if ($this->questionIsStillReferenced($qId)) {
                                    continue;
                                }

                                $q = Question::withTrashed()->find($qId);
                                if ($q && $q->is_snapshot) {
                                    DB::table('answer_choices')->where('question_id', $qId)->delete();
                                    DB::table('spr_correct_answers')->where('question_id', $qId)->delete();
                                    DB::table('question_explanations')->where('question_id', $qId)->delete();
                                    if ($q->passage_id) {
                                        $passageId = $q->passage_id;
                                        $q->forceDelete();
                                        if (! Question::where('passage_id', $passageId)->exists()) {
                                            DB::table('passages')->where('id', $passageId)->delete();
                                        }
                                    } else {
                                        $q->forceDelete();
                                    }
                                }
                            }

                            $mod->forceDelete();
                        }
                    }
                    DB::table('sections')->whereIn('id', $sectionIds)->delete();
                    $lockedTest->forceDelete();
                    $deleted = true;
                });

                if ($deleted) {
                    $purged++;
                }
            } else {
                $purged++;
            }
        }

        return [
            'purged' => $purged,
            'skipped' => $skipped,
            'skipped_reasons' => $skippedReasons,
        ];
    }
}
