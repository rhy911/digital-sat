<?php

namespace Tests\Feature;

use App\Models\AnswerChoice;
use App\Models\Module;
use App\Models\Passage;
use App\Models\Question;
use App\Models\Section;
use App\Models\Test;
use App\Models\User;
use App\Models\UserTest;
use App\Models\UserTestAnswer;
use App\Services\TestManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;
use ZipArchive;

class BulkReimportAndBatchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $teacher;

    private TestManagementService $testManagement;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->teacher = User::factory()->teacher()->create([
            'teacher_approval_status' => 'approved',
            'email_verified_at' => now(),
        ]);
        $this->testManagement = app(TestManagementService::class);
    }

    public function test_single_module_upsert_matches_id_external_id_and_position_with_partial_patching(): void
    {
        [$test, , $module] = $this->makeDraftMathModule($this->teacher);

        $q1 = $this->createMcqQuestion($this->teacher, 'Original Q1', 'EXT-Q1', 'easy', 'A');
        $q2 = $this->createMcqQuestion($this->teacher, 'Original Q2', 'EXT-Q2', 'medium', 'B');
        $module->questions()->attach($q1->id, ['position' => 1]);
        $module->questions()->attach($q2->id, ['position' => 2]);

        $response = $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
            'module_id' => $module->id,
            'mode' => 'upsert',
            'items' => [
                [
                    'question_id' => $q1->id,
                    'stem' => 'Patched Q1 by ID',
                ],
                [
                    'external_id' => 'EXT-Q2',
                    'stem' => 'Patched Q2 by External ID',
                ],
                [
                    'question_number' => 3,
                    'section_type' => 'math',
                    'question_type' => 'multiple_choice',
                    'stem' => 'Newly Appended Q3',
                    'difficulty' => 'hard',
                    'skill_domain' => 'algebra',
                    'choices' => [
                        ['label' => 'A', 'content' => '1', 'is_correct' => false],
                        ['label' => 'B', 'content' => '2', 'is_correct' => true],
                        ['label' => 'C', 'content' => '3', 'is_correct' => false],
                        ['label' => 'D', 'content' => '4', 'is_correct' => false],
                    ],
                ],
            ],
        ]);

        $response->assertCreated();

        $q1Fresh = $q1->fresh('answerChoices');
        $q2Fresh = $q2->fresh('answerChoices');
        $this->assertSame('Patched Q1 by ID', $q1Fresh->stem);
        $this->assertCount(4, $q1Fresh->answerChoices);
        $this->assertSame('Patched Q2 by External ID', $q2Fresh->stem);
        $this->assertCount(4, $q2Fresh->answerChoices);
        $this->assertSame(3, $module->fresh()->questions()->count());

        // CSV partial upsert matching position 1 updates difficulty and syncs provisional irt_b.
        $csvContent = "question_number,difficulty\n1,hard\n";
        $csvFile = UploadedFile::fake()->createWithContent('patch.csv', $csvContent);

        $this->actingAs($this->teacher)->post(route('home-dashboard.questions.bulk-csv-store'), [
            'module_id' => $module->id,
            'mode' => 'upsert',
            'csv_file' => $csvFile,
        ])->assertCreated();

        $this->assertSame('hard', $q1->fresh()->difficulty);
        $this->assertSame(1.4, (float) $q1->fresh()->irt_b);
        $this->assertSame('Patched Q1 by ID', $q1->fresh()->stem);
        $this->assertTrue($test->fresh()->has_unpublished_changes || $test->fresh()->status === 'draft');
    }

    public function test_single_module_replace_syncs_order_and_preserves_answered_history(): void
    {
        [$test, , $module] = $this->makeDraftMathModule($this->teacher);

        $qOrphan = $this->createMcqQuestion($this->teacher, 'Orphan Q1', 'EXT-R1', 'easy');
        $qShared = $this->createMcqQuestion($this->teacher, 'Shared Q2', 'EXT-R2', 'medium');
        $qAnswered = $this->createMcqQuestion($this->teacher, 'Answered Q3', 'EXT-R3', 'hard');

        $module->questions()->attach($qOrphan->id, ['position' => 1]);
        $module->questions()->attach($qShared->id, ['position' => 2]);
        $module->questions()->attach($qAnswered->id, ['position' => 3]);

        // Also share $qShared in another draft module so omit keeps it active.
        [, , $otherModule] = $this->makeDraftMathModule($this->teacher);
        $otherModule->questions()->attach($qShared->id, ['position' => 1]);

        $student = User::factory()->create(['role' => 'student']);
        $userTest = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'status' => 'completed',
        ]);
        $answer = UserTestAnswer::create([
            'user_test_id' => $userTest->id,
            'module_id' => $module->id,
            'question_id' => $qAnswered->id,
            'selected_answer' => 'A',
            'is_correct' => true,
            'question_snapshot' => ['stem' => 'Answered Q3'],
        ]);

        // First replace keeps Q3 at pos 1 and Q2 at pos 2, omitting unreferenced Q1 -> soft-deletes Q1.
        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
            'module_id' => $module->id,
            'mode' => 'replace',
            'items' => [
                ['question_id' => $qAnswered->id],
                ['question_id' => $qShared->id],
            ],
        ])->assertCreated();

        $orderedIds = $module->questions()->orderBy('module_questions.position')->pluck('questions.id')->all();
        $this->assertSame([$qAnswered->id, $qShared->id], $orderedIds);
        $this->assertSoftDeleted('questions', ['id' => $qOrphan->id]);

        // Second replace omits answered Q3: detaches from module without deleting UserTestAnswer or answered Q3.
        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
            'module_id' => $module->id,
            'mode' => 'replace',
            'items' => [
                ['question_id' => $qShared->id],
            ],
        ])->assertCreated();

        $this->assertSame([$qShared->id], $module->questions()->pluck('questions.id')->all());
        $this->assertNotNull($answer->fresh());
        $this->assertFalse($qAnswered->fresh()->trashed());
    }

    public function test_whole_test_import_maps_sections_modules_and_creates_new_draft_test(): void
    {
        $draft = Test::create([
            'title' => 'Target Empty Draft',
            'test_type' => Test::TYPE_FULL,
            'status' => 'draft',
            'created_by' => $this->teacher->id,
        ]);

        $items = [
            [
                'section_type' => 'reading_writing',
                'module_number' => 1,
                'difficulty_level' => 'standard',
                'question_type' => 'multiple_choice',
                'stem' => 'RW Q1',
                'passage' => ['content' => 'Passage text'],
                'difficulty' => 'easy',
                'skill_domain' => 'information_and_ideas',
                'choices' => [
                    ['label' => 'A', 'content' => '1', 'is_correct' => true],
                    ['label' => 'B', 'content' => '2', 'is_correct' => false],
                    ['label' => 'C', 'content' => '3', 'is_correct' => false],
                    ['label' => 'D', 'content' => '4', 'is_correct' => false],
                ],
            ],
            [
                'section_type' => 'math',
                'module_number' => 2,
                'difficulty_level' => 'hard',
                'question_type' => 'student_produced_response',
                'stem' => 'Math Hard SPR',
                'difficulty' => 'hard',
                'skill_domain' => 'algebra',
                'spr_correct_answers' => ['42'],
            ],
        ];

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-preview'), [
            'test_id' => $draft->id,
            'mode' => 'upsert',
            'items' => $items,
        ])->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('data.mode', 'upsert');

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
            'test_id' => $draft->id,
            'mode' => 'upsert',
            'items' => $items,
        ])->assertCreated();

        $draft->refresh();
        $this->assertCount(2, $draft->sections);
        $rwSection = $draft->sections->firstWhere('type', Section::TYPE_RW);
        $mathSection = $draft->sections->firstWhere('type', Section::TYPE_MATH);
        $this->assertNotNull($rwSection);
        $this->assertNotNull($mathSection);
        $this->assertSame(1, $rwSection->modules()->where('module_number', 1)->first()?->questions()->count());
        $this->assertSame(1, $mathSection->modules()->where('module_number', 2)->where('difficulty_level', 'hard')->first()?->questions()->count());

        // Create new draft test flow
        $createResp = $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
            'create_new_test' => true,
            'new_test_title' => 'Imported Whole Draft',
            'new_test_type' => Test::TYPE_FULL,
            'mode' => 'insert',
            'items' => $items,
        ])->assertCreated();

        $createdTestId = $createResp->json('data.test_id');
        $this->assertNotNull($createdTestId);
        $createdTest = Test::with('sections.modules.questions')->findOrFail($createdTestId);
        $this->assertSame('Imported Whole Draft', $createdTest->title);
        $this->assertSame('draft', $createdTest->status);
    }

    public function test_zip_preview_is_auth_scoped_and_commit_promotes_staged_media(): void
    {
        Storage::fake('public');

        [, , $module] = $this->makeDraftMathModule($this->teacher);
        $otherTeacher = User::factory()->teacher()->create([
            'teacher_approval_status' => 'approved',
            'email_verified_at' => now(),
        ]);

        $zipPath = tempnam(sys_get_temp_dir(), 'sat_zip_prev_').'.zip';
        $tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('images/diagram.png', (string) $tinyPng);
        $zip->addFromString('questions.json', json_encode([
            'items' => [
                [
                    'question_type' => 'student_produced_response',
                    'stem' => 'Look at [Media:diagram.png]',
                    'difficulty' => 'easy',
                    'skill_domain' => 'algebra',
                    'spr_correct_answers' => ['5'],
                ],
            ],
        ], JSON_THROW_ON_ERROR));
        $zip->close();

        try {
            $upload = new UploadedFile($zipPath, 'package.zip', 'application/zip', null, true);

            $previewResp = $this->actingAs($this->teacher)->post(route('home-dashboard.questions.bulk-zip-preview'), [
                'module_id' => $module->id,
                'mode' => 'insert',
                'zip_file' => $upload,
            ])->assertOk();

            $token = (string) $previewResp->json('data.preview_token');
            $this->assertNotEmpty($token);
            $previewStem = (string) $previewResp->json('data.items.0.stem');
            $this->assertSame(1, preg_match('#zip-preview-media/'.preg_quote($token, '#').'/([A-Za-z0-9._-]+)#', $previewStem, $stagedMatch));
            $stagedFilename = $stagedMatch[1];

            // Another teacher cannot read this user's staged preview media.
            $this->actingAs($otherTeacher)->get(route('home-dashboard.questions.zip-preview-media', [
                'token' => $token,
                'filename' => $stagedFilename,
            ]))->assertNotFound();

            // Owner teacher can stream staged preview media.
            $this->actingAs($this->teacher)->get(route('home-dashboard.questions.zip-preview-media', [
                'token' => $token,
                'filename' => $stagedFilename,
            ]))->assertOk();

            // Commit edited preview items promotes staged media to public storage.
            $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
                'module_id' => $module->id,
                'mode' => 'insert',
                'preview_token' => $token,
                'items' => $previewResp->json('data.items'),
            ])->assertCreated();

            $saved = $module->fresh('questions')->questions->first();
            $this->assertInstanceOf(Question::class, $saved);
            $this->assertStringContainsString('/media/', $saved->stem);
            $this->assertTrue(preg_match('#/media/([A-Za-z0-9._-]+)#', $saved->stem, $m) === 1);
            Storage::disk('public')->assertExists('media/'.$m[1]);
        } finally {
            @unlink($zipPath);
        }
    }

    public function test_round_trip_exports_for_module_test_and_question_bank(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('media/sample_rt.png', 'fake-png-bytes');

        [$test, , $module] = $this->makeDraftMathModule($this->teacher);
        $tinyPngBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
        $q1 = $this->createMcqQuestion($this->teacher, 'Export stem ![img](/media/sample_rt.png "diagram") and <img src="/media/sample_rt.png" alt="fig">', 'EXP-1', 'easy');
        $q1->explanation()->create([
            'explanation' => "Step diagram ![](data:image/png;base64,{$tinyPngBase64})",
        ]);
        $q2 = $this->createMcqQuestion($this->teacher, 'Second bank question', 'EXP-2', 'hard');
        $module->questions()->attach($q1->id, ['position' => 1]);
        $module->questions()->attach($q2->id, ['position' => 2]);

        // Module JSON export & CSV export
        $modJsonResp = $this->actingAs($this->teacher)->get(route('home-dashboard.modules.export', ['id' => $module->id, 'format' => 'json']))->assertOk();
        $modPayload = json_decode((string) $modJsonResp->getContent(), true);
        $this->assertCount(2, $modPayload['items']);

        $csvResp = $this->actingAs($this->teacher)->get(route('home-dashboard.modules.export', ['id' => $module->id, 'format' => 'csv']))->assertOk();
        $this->assertTrue(str_starts_with((string) $csvResp->getContent(), "\xEF\xBB\xBF"));

        // Question Bank filtered JSON & CSV
        $qbResp = $this->actingAs($this->teacher)->get(route('home-dashboard.questions.export', [
            'format' => 'json',
            'ids' => "{$q1->id}",
        ]))->assertOk();
        $qbPayload = json_decode((string) $qbResp->getContent(), true);
        $this->assertCount(1, $qbPayload['items']);
        $this->assertSame($q1->id, $qbPayload['items'][0]['question_id']);

        // Test ZIP export bundles questions.json with [Media:...] and images/ entry.
        ob_start();
        $zipDownload = $this->actingAs($this->teacher)->get(route('home-dashboard.tests.export', ['id' => $test->id, 'format' => 'zip']))->assertOk();
        $baseResponse = $zipDownload->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $baseResponse);
        $zipFile = $baseResponse->getFile()->getPathname();
        $expectedExportDir = str_replace('\\', '/', rtrim(Storage::disk('local')->path('temp/exports'), '/\\'));
        $this->assertStringStartsWith($expectedExportDir.'/', str_replace('\\', '/', $zipFile));
        ob_end_clean();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipFile) === true);
        $exportedJson = json_decode((string) $zip->getFromName('questions.json'), true);
        $this->assertCount(2, $exportedJson['items']);
        $this->assertStringContainsString('[Media:sample_rt.png]', $exportedJson['items'][0]['stem']);
        $this->assertStringNotContainsString('<img', $exportedJson['items'][0]['stem']);
        $this->assertNotFalse($zip->getFromName('images/sample_rt.png'));
        $this->assertSame(1, preg_match('/\[Media:(embedded_[a-f0-9]+\.png)\]/', (string) ($exportedJson['items'][0]['explanation'] ?? ''), $embMatch));
        $this->assertSame(base64_decode($tinyPngBase64, true), $zip->getFromName('images/'.$embMatch[1]));
        $zip->close();
        @unlink($zipFile);

        // Re-import exported JSON into a second draft module via upsert.
        [, , $targetModule] = $this->makeDraftMathModule($this->teacher);
        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
            'module_id' => $targetModule->id,
            'mode' => 'upsert',
            'items' => array_map(fn (array $it) => array_diff_key($it, ['question_id' => true]), $modPayload['items']),
        ])->assertCreated();

        $this->assertSame(2, $targetModule->questions()->count());
    }

    public function test_mutable_draft_while_published_republish_archive_and_snapshot_immutability(): void
    {
        $draft = $this->makePublishableDraftTest($this->teacher);
        $published = $this->testManagement->publishTest($draft, $this->admin);
        $family = $draft->fresh()->family;
        $this->assertTrue($family->is_published);

        $draftModule = $draft->sections->firstOrFail()->modules->firstOrFail();
        $draftQuestion = $draftModule->questions->firstOrFail();

        // Editing draft question while published sets dirty flag instead of throwing 409/422.
        $this->actingAs($this->teacher)->putJson(route('home-dashboard.questions.update', $draftQuestion->id), [
            'stem' => 'Draft stem updated while published',
            'passage_content' => 'Updated draft passage content.',
            'question_type' => 'multiple_choice',
            'difficulty' => 'hard',
            'skill_domain' => 'standard_english_conventions',
            'skill_subdomain' => 'boundaries',
            'correct_choice' => 'A',
            'choices' => [
                ['label' => 'A', 'content' => '1', 'is_correct' => true],
                ['label' => 'B', 'content' => '2', 'is_correct' => false],
                ['label' => 'C', 'content' => '3', 'is_correct' => false],
                ['label' => 'D', 'content' => '4', 'is_correct' => false],
            ],
        ])->assertOk();

        $this->assertTrue((bool) $draft->fresh()->has_unpublished_changes);

        // Snapshot remains untouched and rejects direct mutation.
        $publishedFresh = $published->fresh(['sections.modules.questions']);
        $snapshotModule = $publishedFresh->sections->firstOrFail()->modules->firstOrFail();
        $snapshotQuestion = $snapshotModule->questions->firstOrFail();
        $this->assertTrue((bool) $snapshotQuestion->is_snapshot);
        $this->assertNotSame('Draft stem updated while published', $snapshotQuestion->stem);

        $this->actingAs($this->admin)->putJson(route('home-dashboard.tests.update', $published->id), [
            'title' => 'Attempted Snapshot Mutation',
        ])->assertStatus(409);

        $this->actingAs($this->admin)->putJson(route('home-dashboard.modules.update', $snapshotModule->id), [
            'duration_minutes' => 99,
        ])->assertUnprocessable();

        $this->actingAs($this->admin)->putJson(route('home-dashboard.questions.update', $snapshotQuestion->id), [
            'stem' => 'Hack snapshot',
            'question_type' => 'multiple_choice',
            'difficulty' => 'easy',
            'skill_domain' => 'algebra',
            'correct_choice' => 'A',
            'choices' => [
                ['label' => 'A', 'content' => '1', 'is_correct' => true],
                ['label' => 'B', 'content' => '2', 'is_correct' => false],
                ['label' => 'C', 'content' => '3', 'is_correct' => false],
                ['label' => 'D', 'content' => '4', 'is_correct' => false],
            ],
        ])->assertUnprocessable();

        // Direct republish on draft produces v2 and clears dirty flag.
        $this->actingAs($this->teacher)->putJson(route('home-dashboard.tests.update', $draft->id), [
            'republish' => true,
        ])->assertOk();

        $this->assertFalse((bool) $draft->fresh()->has_unpublished_changes);
        $this->assertSame(2, $family->fresh()->version_counter);

        // Archiving unpublishes family.
        $this->actingAs($this->teacher)->putJson(route('home-dashboard.tests.update', $draft->id), [
            'status' => 'archived',
        ])->assertOk();

        $this->assertFalse((bool) $family->fresh()->is_published);
    }

    public function test_batch_endpoints_detach_reorder_recycle_bin_and_answer_preservation(): void
    {
        [$test1, $sec1, $mod1] = $this->makeDraftMathModule($this->teacher);
        [$test2, , $mod2] = $this->makeDraftMathModule($this->teacher);

        $q1 = $this->createMcqQuestion($this->teacher, 'Batch Q1', null, 'easy');
        $q2 = $this->createMcqQuestion($this->teacher, 'Batch Q2', null, 'medium');
        $q3 = $this->createMcqQuestion($this->teacher, 'Batch Q3', null, 'hard');
        $mod1->questions()->attach($q1->id, ['position' => 1]);
        $mod1->questions()->attach($q2->id, ['position' => 2]);
        $mod1->questions()->attach($q3->id, ['position' => 3]);

        // Reorder module questions
        $this->actingAs($this->teacher)->putJson(route('home-dashboard.modules.reorder-questions', $mod1->id), [
            'question_ids' => [$q3->id, $q1->id, $q2->id],
        ])->assertOk();
        $this->assertSame([$q3->id, $q1->id, $q2->id], $mod1->questions()->orderBy('module_questions.position')->pluck('questions.id')->all());

        // Single detach resequences 1..2
        $this->actingAs($this->teacher)->deleteJson(route('home-dashboard.questions.detach', ['id' => $q1->id, 'module_id' => $mod1->id]))
            ->assertOk();
        $this->assertSame(
            [$q3->id => 1, $q2->id => 2],
            DB::table('module_questions')->where('module_id', $mod1->id)->orderBy('position')->pluck('position', 'question_id')->all()
        );

        // Question batch update syncs metadata and IRT
        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.batch-update'), [
            'question_ids' => [$q2->id, $q3->id],
            'difficulty' => 'easy',
            'is_pretest' => true,
        ])->assertOk();
        $this->assertSame(-1.2, (float) $q2->fresh()->irt_b);
        $this->assertTrue((bool) $q3->fresh()->is_pretest);

        // Question batch attach (copies into mod2 without mutating mod1 item)
        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.batch-attach'), [
            'question_ids' => [$q2->id],
            'module_id' => $mod2->id,
            'action' => 'attach',
        ])->assertOk();
        $this->assertSame(1, $mod2->questions()->count());
        $attachedQuestion = $mod2->fresh('questions')->questions->first();
        $this->assertInstanceOf(Question::class, $attachedQuestion);
        $this->assertNotSame($q2->id, $attachedQuestion->id);

        // Module update allows keeping own unique key
        $this->actingAs($this->teacher)->putJson(route('home-dashboard.modules.update', $mod1->id), [
            'key' => $mod1->key,
            'duration_minutes' => 40,
        ])->assertOk();
        $this->assertSame(40, $mod1->fresh()->duration_minutes);

        // Answered question delete guard + admin force keeps UserTestAnswer intact
        $student = User::factory()->create(['role' => 'student']);
        $userTest = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test1->id,
            'status' => 'completed',
        ]);
        $studentAnswer = UserTestAnswer::create([
            'user_test_id' => $userTest->id,
            'module_id' => $mod1->id,
            'question_id' => $q2->id,
            'selected_answer' => 'A',
            'is_correct' => true,
            'question_snapshot' => ['stem' => 'Batch Q2'],
        ]);

        $this->actingAs($this->admin)->postJson(route('home-dashboard.questions.batch-delete'), [
            'question_ids' => [$q2->id],
            'force' => false,
        ])->assertUnprocessable();

        $this->actingAs($this->admin)->postJson(route('home-dashboard.questions.batch-delete'), [
            'question_ids' => [$q2->id],
            'force' => true,
        ])->assertOk();
        $this->assertSoftDeleted('questions', ['id' => $q2->id]);
        $this->assertNotNull($studentAnswer->fresh());

        // Module batch update & Test batch status
        $this->actingAs($this->teacher)->postJson(route('home-dashboard.modules.batch-update'), [
            'module_ids' => [$mod1->id, $mod2->id],
            'is_public' => true,
        ])->assertOk();
        $this->assertTrue((bool) $mod1->fresh()->is_public);

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.tests.batch-status'), [
            'test_ids' => [$test2->id],
            'action' => 'set_public',
            'is_public' => true,
        ])->assertOk();
        $this->assertTrue((bool) $test2->fresh()->is_public);

        // Batch delete test2 with children -> Recycle Bin batch restore top-down -> batch destroy forever bottom-up
        $this->actingAs($this->teacher)->postJson(route('home-dashboard.tests.batch-delete'), [
            'test_ids' => [$test2->id],
            'delete_children' => true,
        ])->assertOk();
        $this->assertSoftDeleted('tests', ['id' => $test2->id]);
        $this->assertSoftDeleted('modules', ['id' => $mod2->id]);

        $sec2 = $test2->sections()->withTrashed()->first();
        $this->assertNotNull($sec2);

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.recycle-bin.batch-restore'), [
            'items' => [
                ['type' => 'module', 'id' => $mod2->id],
                ['type' => 'test', 'id' => $test2->id],
                ['type' => 'section', 'id' => $sec2->id],
            ],
        ])->assertOk();
        $this->assertFalse($test2->fresh()->trashed());
        $this->assertFalse($mod2->fresh()->trashed());

        // Delete test2 again, then permanently delete bottom-up in one batch request
        $this->actingAs($this->teacher)->postJson(route('home-dashboard.tests.batch-delete'), [
            'test_ids' => [$test2->id],
            'delete_children' => true,
        ])->assertOk();

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.recycle-bin.batch-delete'), [
            'items' => [
                ['type' => 'test', 'id' => $test2->id],
                ['type' => 'section', 'id' => $sec2->id],
                ['type' => 'module', 'id' => $mod2->id],
            ],
        ])->assertOk();
        $this->assertNull(Test::withTrashed()->find($test2->id));
        $this->assertNull(Module::withTrashed()->find($mod2->id));
    }

    public function test_rw_missing_passage_creation_and_irt_calibration_behavior(): void
    {
        $rwQuestion = Question::create([
            'stem' => 'Reading question without passage',
            'question_type' => Question::TYPE_MCQ,
            'difficulty' => 'easy',
            'section_type' => Section::TYPE_RW,
            'skill_domain' => 'craft_and_structure',
            'skill_subdomain' => 'words_in_context',
            'is_complete' => true,
            'created_by' => $this->teacher->id,
        ]);
        foreach (['A', 'B', 'C', 'D'] as $i => $lbl) {
            AnswerChoice::create([
                'question_id' => $rwQuestion->id,
                'label' => $lbl,
                'content' => "Option {$lbl}",
                'is_correct' => $i === 0,
                'order' => $i + 1,
            ]);
        }

        $this->assertSame(-1.2, (float) $rwQuestion->irt_b);
        $this->assertSame('provisional', $rwQuestion->irt_calibration_status);

        // Updating easy -> hard without explicit IRT updates provisional irt_b to 1.4 and creates missing Passage.
        $this->actingAs($this->teacher)->putJson(route('home-dashboard.questions.update', $rwQuestion->id), [
            'stem' => 'Reading question with new passage',
            'passage_content' => 'Created passage text from edit modal.',
            'question_type' => 'multiple_choice',
            'difficulty' => 'hard',
            'skill_domain' => 'craft_and_structure',
            'correct_choice' => 'A',
            'choices' => [
                ['label' => 'A', 'content' => 'Option A', 'is_correct' => true],
                ['label' => 'B', 'content' => 'Option B', 'is_correct' => false],
                ['label' => 'C', 'content' => 'Option C', 'is_correct' => false],
                ['label' => 'D', 'content' => 'Option D', 'is_correct' => false],
            ],
        ])->assertOk();

        $rwFresh = $rwQuestion->fresh('passage');
        $this->assertNotNull($rwFresh->passage_id);
        $this->assertSame('Created passage text from edit modal.', $rwFresh->passage->content);
        $this->assertSame(1.4, (float) $rwFresh->irt_b);
        $this->assertSame('provisional', $rwFresh->irt_calibration_status);

        // Providing changed IRT promotes calibration status to calibrated.
        $this->actingAs($this->teacher)->putJson(route('home-dashboard.questions.update', $rwQuestion->id), [
            'stem' => 'Calibrated reading question',
            'passage_content' => 'Created passage text from edit modal.',
            'question_type' => 'multiple_choice',
            'difficulty' => 'hard',
            'skill_domain' => 'craft_and_structure',
            'correct_choice' => 'A',
            'irt_b' => 0.75,
            'choices' => [
                ['label' => 'A', 'content' => 'Option A', 'is_correct' => true],
                ['label' => 'B', 'content' => 'Option B', 'is_correct' => false],
                ['label' => 'C', 'content' => 'Option C', 'is_correct' => false],
                ['label' => 'D', 'content' => 'Option D', 'is_correct' => false],
            ],
        ])->assertOk();

        $this->assertSame('calibrated', $rwQuestion->fresh()->irt_calibration_status);
        $this->assertSame(0.75, (float) $rwQuestion->fresh()->irt_b);

        // Changing difficulty once calibrated preserves manual irt_b.
        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.batch-update'), [
            'question_ids' => [$rwQuestion->id],
            'difficulty' => 'easy',
        ])->assertOk();

        $this->assertSame(0.75, (float) $rwQuestion->fresh()->irt_b);
    }

    public function test_zip_import_and_json_preview_strip_embedded_unauthorized_test_id_and_block_direct_idor(): void
    {
        [, , $ownedModule] = $this->makeDraftMathModule($this->teacher);
        $otherTeacher = User::factory()->teacher()->create([
            'teacher_approval_status' => 'approved',
            'email_verified_at' => now(),
        ]);
        [$foreignTest] = $this->makeDraftMathModule($otherTeacher);

        $zipPath = tempnam(sys_get_temp_dir(), 'sat_zip_idor_').'.zip';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('questions.json', json_encode([
            'test_id' => $foreignTest->id,
            'items' => [
                [
                    'section_type' => 'math',
                    'module_number' => 1,
                    'difficulty_level' => 'standard',
                    'question_type' => 'student_produced_response',
                    'stem' => 'IDOR test SPR',
                    'difficulty' => 'easy',
                    'skill_domain' => 'algebra',
                    'spr_correct_answers' => ['7'],
                ],
            ],
        ], JSON_THROW_ON_ERROR));
        $zip->close();

        try {
            $uploadPreview = new UploadedFile($zipPath, 'idor.zip', 'application/zip', null, true);
            $this->actingAs($this->teacher)->post(route('home-dashboard.questions.bulk-zip-preview'), [
                'module_id' => $ownedModule->id,
                'mode' => 'insert',
                'zip_file' => $uploadPreview,
            ])->assertOk()
                ->assertJsonPath('data.module_id', $ownedModule->id)
                ->assertJsonPath('data.test_id', null);

            $uploadImport = new UploadedFile($zipPath, 'idor.zip', 'application/zip', null, true);
            $this->actingAs($this->teacher)->post(route('home-dashboard.questions.bulk-zip'), [
                'module_id' => $ownedModule->id,
                'mode' => 'insert',
                'zip_file' => $uploadImport,
            ])->assertCreated();

            $this->assertSame(1, $ownedModule->fresh()->questions()->count());
            $this->assertSame(0, $foreignTest->fresh()->sections->firstOrFail()->modules->firstOrFail()->questions()->count());

            // JSON preview carrying an explicit unauthorized test_id alongside an owned module_id must be rejected.
            $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-preview'), [
                'module_id' => $ownedModule->id,
                'test_id' => $foreignTest->id,
                'items' => [
                    [
                        'section_type' => 'math',
                        'question_type' => 'student_produced_response',
                        'stem' => 'Blocked dual target',
                        'difficulty' => 'easy',
                        'skill_domain' => 'algebra',
                        'spr_correct_answers' => ['8'],
                    ],
                ],
            ])->assertForbidden();

            // Uploaded json_file wrapper with embedded unauthorized test_id and explicit owned module_id uses module_id only.
            $jsonUpload = UploadedFile::fake()->createWithContent('wrapped.json', json_encode([
                'test_id' => $foreignTest->id,
                'items' => [
                    [
                        'question_type' => 'student_produced_response',
                        'stem' => 'Owned module wins over embedded file meta',
                        'difficulty' => 'easy',
                        'skill_domain' => 'algebra',
                        'spr_correct_answers' => ['9'],
                    ],
                ],
            ], JSON_THROW_ON_ERROR));

            $this->actingAs($this->teacher)->post(route('home-dashboard.questions.bulk-preview'), [
                'module_id' => $ownedModule->id,
                'json_file' => $jsonUpload,
            ])->assertOk()
                ->assertJsonPath('data.module_id', $ownedModule->id)
                ->assertJsonPath('data.test_id', null);
        } finally {
            @unlink($zipPath);
        }
    }

    public function test_create_new_draft_test_succeeds_for_section_only_and_custom_test(): void
    {
        $rwResp = $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
            'create_new_test' => true,
            'new_test_title' => 'Imported Section Only',
            'new_test_type' => Test::TYPE_SECTION_ONLY,
            'mode' => 'insert',
            'items' => [
                [
                    'section_type' => 'reading_writing',
                    'module_number' => 1,
                    'difficulty_level' => 'standard',
                    'question_type' => 'multiple_choice',
                    'stem' => 'Section only Q1',
                    'passage' => ['content' => 'Short passage'],
                    'difficulty' => 'medium',
                    'skill_domain' => 'information_and_ideas',
                    'choices' => [
                        ['label' => 'A', 'content' => 'Yes', 'is_correct' => true],
                        ['label' => 'B', 'content' => 'No', 'is_correct' => false],
                        ['label' => 'C', 'content' => 'Maybe', 'is_correct' => false],
                        ['label' => 'D', 'content' => 'None', 'is_correct' => false],
                    ],
                ],
            ],
        ])->assertCreated();

        $sectionOnly = Test::with('sections.modules.questions')->findOrFail($rwResp->json('data.test_id'));
        $this->assertSame(Test::TYPE_SECTION_ONLY, $sectionOnly->test_type);
        $this->assertSame('draft', $sectionOnly->status);
        $this->assertCount(1, $sectionOnly->sections);
        $this->assertGreaterThan(0, (int) $sectionOnly->total_duration_minutes);

        $customResp = $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
            'create_new_test' => true,
            'new_test_title' => 'Imported Custom Test',
            'new_test_type' => Test::TYPE_CUSTOM,
            'mode' => 'insert',
            'items' => [
                [
                    'section_type' => 'math',
                    'module_number' => 1,
                    'difficulty_level' => 'standard',
                    'question_type' => 'student_produced_response',
                    'stem' => 'Custom Q1',
                    'difficulty' => 'easy',
                    'skill_domain' => 'algebra',
                    'spr_correct_answers' => ['12'],
                ],
            ],
        ])->assertCreated();

        $customTest = Test::with('sections.modules.questions')->findOrFail($customResp->json('data.test_id'));
        $this->assertSame(Test::TYPE_CUSTOM, $customTest->test_type);
        $this->assertCount(1, $customTest->sections);
        $this->assertGreaterThan(0, (int) $customTest->total_duration_minutes);
    }

    public function test_round_trip_provisional_irt_and_passage_metadata_are_preserved(): void
    {
        $sourceTest = Test::create([
            'title' => 'Source RW Test',
            'test_type' => Test::TYPE_MODULE_ONLY,
            'status' => 'draft',
            'created_by' => $this->teacher->id,
        ]);
        $sourceSection = Section::create([
            'test_id' => $sourceTest->id,
            'name' => 'Reading and Writing',
            'type' => Section::TYPE_RW,
            'order' => 1,
            'created_by' => $this->teacher->id,
        ]);
        $sourceMod = Module::create([
            'section_id' => $sourceSection->id,
            'key' => uniqid('RW_SRC_'),
            'module_number' => 1,
            'difficulty_level' => Module::DIFFICULTY_STANDARD,
            'duration_minutes' => 32,
            'total_questions' => 27,
            'order' => 1,
            'created_by' => $this->teacher->id,
        ]);
        $sourceMod->sections()->syncWithoutDetaching([$sourceSection->id]);

        $passage = Passage::create([
            'content' => 'Source passage body text.',
            'passage_type' => 'single',
            'genre' => 'humanities',
            'source_title' => 'Atmospheric Observations',
            'source_author' => 'Dr. Ada Lin',
            'source_year' => 2024,
            'word_count' => 142,
        ]);
        $q = Question::create([
            'passage_id' => $passage->id,
            'stem' => 'What can be inferred?',
            'question_type' => Question::TYPE_MCQ,
            'difficulty' => 'easy',
            'section_type' => Section::TYPE_RW,
            'skill_domain' => 'information_and_ideas',
            'skill_subdomain' => 'inferences',
            'is_complete' => true,
            'created_by' => $this->teacher->id,
        ]);
        foreach (['A', 'B', 'C', 'D'] as $i => $lbl) {
            AnswerChoice::create([
                'question_id' => $q->id,
                'label' => $lbl,
                'content' => "Choice {$lbl}",
                'is_correct' => $i === 0,
                'order' => $i + 1,
            ]);
        }
        $sourceMod->questions()->attach($q->id, ['position' => 1]);

        $exportResp = $this->actingAs($this->teacher)->get(route('home-dashboard.modules.export', ['id' => $sourceMod->id, 'format' => 'json']))
            ->assertOk();
        $exported = json_decode((string) $exportResp->getContent(), true);
        $this->assertSame('provisional', $exported['items'][0]['irt_calibration_status']);
        $this->assertSame('Atmospheric Observations', $exported['items'][0]['passage']['source_title']);

        $destTest = Test::create([
            'title' => 'Dest RW Test',
            'test_type' => Test::TYPE_MODULE_ONLY,
            'status' => 'draft',
            'created_by' => $this->teacher->id,
        ]);
        $destSection = Section::create([
            'test_id' => $destTest->id,
            'name' => 'Reading and Writing',
            'type' => Section::TYPE_RW,
            'order' => 1,
            'created_by' => $this->teacher->id,
        ]);
        $destMod = Module::create([
            'section_id' => $destSection->id,
            'key' => uniqid('RW_DST_'),
            'module_number' => 1,
            'difficulty_level' => Module::DIFFICULTY_STANDARD,
            'duration_minutes' => 32,
            'total_questions' => 27,
            'order' => 1,
            'created_by' => $this->teacher->id,
        ]);
        $destMod->sections()->syncWithoutDetaching([$destSection->id]);

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
            'module_id' => $destMod->id,
            'mode' => 'insert',
            'items' => array_map(fn (array $it) => array_diff_key($it, ['question_id' => true, 'passage_id' => true]), $exported['items']),
        ])->assertCreated();

        $copied = $destMod->fresh(['questions.passage'])->questions->firstOrFail();
        $this->assertSame('provisional', $copied->irt_calibration_status);
        $this->assertSame(-1.2, (float) $copied->irt_b);
        $this->assertNotNull($copied->passage);
        $this->assertSame('Atmospheric Observations', $copied->passage->source_title);
        $this->assertSame('Dr. Ada Lin', $copied->passage->source_author);
        $this->assertSame(2024, (int) $copied->passage->source_year);
        $this->assertSame(142, $copied->passage->word_count);

        // Changing difficulty on the round-tripped copy still auto-syncs provisional irt_b.
        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.batch-update'), [
            'question_ids' => [$copied->id],
            'difficulty' => 'hard',
        ])->assertOk();
        $this->assertSame(1.4, (float) $copied->fresh()->irt_b);
    }

    public function test_pivot_attached_module_blocks_import_and_attach_on_published_snapshot_and_archived_test(): void
    {
        [, , $module] = $this->makeDraftMathModule($this->teacher);

        $snapshotTest = Test::create([
            'title' => 'Snapshot Container',
            'test_type' => Test::TYPE_MODULE_ONLY,
            'status' => 'active',
            'version_number' => 1,
            'created_by' => $this->teacher->id,
        ]);
        $snapshotSection = Section::create([
            'test_id' => $snapshotTest->id,
            'name' => 'Math',
            'type' => Section::TYPE_MATH,
            'order' => 1,
            'created_by' => $this->teacher->id,
        ]);
        // Attach only via pivot table (module->section_id remains pointed to draft).
        $module->sections()->attach($snapshotSection->id);

        $extraQ = $this->createMcqQuestion($this->teacher, 'Extra attach question', null, 'easy');

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
            'module_id' => $module->id,
            'mode' => 'insert',
            'items' => [
                [
                    'question_type' => 'student_produced_response',
                    'stem' => 'Blocked snapshot pivot',
                    'difficulty' => 'easy',
                    'skill_domain' => 'algebra',
                    'spr_correct_answers' => ['1'],
                ],
            ],
        ])->assertUnprocessable();

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.attach'), [
            'module_id' => $module->id,
            'question_id' => $extraQ->id,
            'position' => 1,
        ])->assertUnprocessable();

        [$archivedTest, , $archivedMod] = $this->makeDraftMathModule($this->teacher);
        $archivedTest->update(['status' => 'archived']);

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
            'module_id' => $archivedMod->id,
            'mode' => 'insert',
            'items' => [
                [
                    'question_type' => 'student_produced_response',
                    'stem' => 'Blocked archived',
                    'difficulty' => 'easy',
                    'skill_domain' => 'algebra',
                    'spr_correct_answers' => ['1'],
                ],
            ],
        ])->assertUnprocessable();

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.attach'), [
            'module_id' => $archivedMod->id,
            'question_id' => $extraQ->id,
            'position' => 1,
        ])->assertUnprocessable();
    }

    /**
     * @return array{0: Test, 1: Section, 2: Module}
     */
    private function makeDraftMathModule(User $owner): array
    {
        $test = Test::create([
            'title' => uniqid('Draft '),
            'test_type' => Test::TYPE_MODULE_ONLY,
            'status' => 'draft',
            'created_by' => $owner->id,
        ]);
        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'Math',
            'type' => Section::TYPE_MATH,
            'order' => 1,
            'created_by' => $owner->id,
        ]);
        $module = Module::create([
            'section_id' => $section->id,
            'key' => uniqid('KEY_'),
            'module_number' => 1,
            'difficulty_level' => Module::DIFFICULTY_STANDARD,
            'duration_minutes' => 35,
            'total_questions' => 22,
            'order' => 1,
            'created_by' => $owner->id,
        ]);
        $module->sections()->syncWithoutDetaching([$section->id]);

        return [$test, $section, $module];
    }

    private function createMcqQuestion(
        User $owner,
        string $stem,
        ?string $externalId,
        string $difficulty,
        string $correct = 'A',
    ): Question {
        $q = Question::create([
            'stem' => $stem,
            'external_id' => $externalId,
            'question_type' => Question::TYPE_MCQ,
            'difficulty' => $difficulty,
            'section_type' => Section::TYPE_MATH,
            'skill_domain' => 'algebra',
            'skill_subdomain' => 'linear_equations_in_one_variable',
            'is_pretest' => false,
            'is_complete' => true,
            'created_by' => $owner->id,
        ]);

        foreach (['A', 'B', 'C', 'D'] as $i => $lbl) {
            AnswerChoice::create([
                'question_id' => $q->id,
                'label' => $lbl,
                'content' => "Choice {$lbl}",
                'is_correct' => $lbl === $correct,
                'order' => $i + 1,
            ]);
        }

        return $q;
    }

    private function makePublishableDraftTest(User $owner): Test
    {
        $draft = $this->testManagement->generateFullSatStructure(uniqid('Publishable '), Test::TYPE_MODULE_ONLY);
        $draft->update(['created_by' => $owner->id]);

        foreach ($draft->sections as $section) {
            $section->update(['created_by' => $owner->id]);
            foreach ($section->modules as $module) {
                $module->update(['created_by' => $owner->id]);
                for ($i = 1; $i <= 2; $i++) {
                    $passageId = null;
                    if ($section->type === Section::TYPE_RW) {
                        $passageId = Passage::create(['content' => "Passage {$i}"])->id;
                    }
                    $q = Question::create([
                        'stem' => "Publish Q{$i}",
                        'passage_id' => $passageId,
                        'section_type' => $section->type,
                        'question_type' => Question::TYPE_MCQ,
                        'difficulty' => 'medium',
                        'skill_domain' => $section->type === Section::TYPE_RW ? 'standard_english_conventions' : 'algebra',
                        'skill_subdomain' => $section->type === Section::TYPE_RW ? 'boundaries' : 'linear_equations_in_one_variable',
                        'created_by' => $owner->id,
                        'is_complete' => true,
                    ]);
                    foreach (['A', 'B', 'C', 'D'] as $idx => $lbl) {
                        AnswerChoice::create([
                            'question_id' => $q->id,
                            'label' => $lbl,
                            'content' => "Opt {$lbl}",
                            'is_correct' => $lbl === 'A',
                            'order' => $idx + 1,
                        ]);
                    }
                    $module->questions()->attach($q->id, ['position' => $i]);
                }
            }
        }

        return $draft->fresh(['sections.modules.questions.answerChoices', 'sections.modules.questions.passage']);
    }

    public function test_preview_reports_capacity_warnings_by_import_mode_and_whole_test_scope(): void
    {
        [, , $module] = $this->makeDraftMathModule($this->teacher);
        $module->update(['total_questions' => 2]);

        $q1 = $this->createMcqQuestion($this->teacher, 'Cap Q1', 'CAP-1', 'easy');
        $q2 = $this->createMcqQuestion($this->teacher, 'Cap Q2', 'CAP-2', 'medium');
        $module->questions()->attach($q1->id, ['position' => 1]);
        $module->questions()->attach($q2->id, ['position' => 2]);

        $newItem = [
            'question_type' => 'multiple_choice',
            'difficulty' => 'easy',
            'skill_domain' => 'algebra',
            'stem' => 'New question 3',
            'choices' => ['A' => '1', 'B' => '2', 'C' => '3', 'D' => '4'],
            'correct_choice' => 'A',
        ];

        // Insert into full 2/2 module warns 2 -> 3 / 2 (+1 over).
        $insertPreview = $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-preview'), [
            'module_id' => $module->id,
            'mode' => 'insert',
            'items' => [$newItem],
        ])->assertOk()->json('data');

        $this->assertCount(1, $insertPreview['summary']['capacity_warnings']);
        $this->assertSame(2, $insertPreview['summary']['capacity_warnings'][0]['current_count']);
        $this->assertSame(3, $insertPreview['summary']['capacity_warnings'][0]['projected_count']);
        $this->assertSame(2, $insertPreview['summary']['capacity_warnings'][0]['limit']);
        $this->assertSame(1, $insertPreview['summary']['capacity_warnings'][0]['excess']);

        // Upsert matching existing external_id adds 0 net questions -> no warning.
        $upsertClean = $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-preview'), [
            'module_id' => $module->id,
            'mode' => 'upsert',
            'items' => [['external_id' => 'CAP-1', 'stem' => 'Patched Q1']],
        ])->assertOk()->json('data');
        $this->assertSame([], $upsertClean['summary']['capacity_warnings']);

        // Upsert with 1 match + 1 unmatched new item -> projected 3 > 2.
        $upsertOver = $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-preview'), [
            'module_id' => $module->id,
            'mode' => 'upsert',
            'items' => [['external_id' => 'CAP-1', 'stem' => 'Patched Q1'], $newItem],
        ])->assertOk()->json('data');
        $this->assertCount(1, $upsertOver['summary']['capacity_warnings']);

        // Replace with 2 items -> projected 2 <= 2 (clean); with 3 items -> projected 3 > 2 (warns).
        $replaceClean = $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-preview'), [
            'module_id' => $module->id,
            'mode' => 'replace',
            'items' => [['external_id' => 'CAP-1'], ['external_id' => 'CAP-2']],
        ])->assertOk()->json('data');
        $this->assertSame([], $replaceClean['summary']['capacity_warnings']);

        $replaceOver = $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-preview'), [
            'module_id' => $module->id,
            'mode' => 'replace',
            'items' => [['external_id' => 'CAP-1'], ['external_id' => 'CAP-2'], $newItem],
        ])->assertOk()->json('data');
        $this->assertCount(1, $replaceOver['summary']['capacity_warnings']);

        // Whole-test new draft preview warns when uncreated Math bucket exceeds 22 questions.
        $wholeTestItems = [];
        for ($i = 1; $i <= 23; $i++) {
            $wholeTestItems[] = $newItem + ['section_type' => 'math', 'module_number' => 1, 'difficulty_level' => 'standard', 'stem' => "Whole Q{$i}"];
        }
        $wholePreview = $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-preview'), [
            'create_new_test' => true,
            'new_test_title' => 'Overfull Whole Preview',
            'new_test_type' => Test::TYPE_CUSTOM,
            'mode' => 'insert',
            'items' => $wholeTestItems,
        ])->assertOk()->json('data');

        $this->assertCount(1, $wholePreview['summary']['capacity_warnings']);
        $this->assertSame(23, $wholePreview['summary']['capacity_warnings'][0]['projected_count']);
        $this->assertSame(Module::MATH_QUESTIONS, $wholePreview['summary']['capacity_warnings'][0]['limit']);
    }

    public function test_capacity_confirmation_gate_protects_import_attach_and_module_resize_and_allows_override(): void
    {
        [, , $module] = $this->makeDraftMathModule($this->teacher);
        $module->update(['total_questions' => 1]);
        $q1 = $this->createMcqQuestion($this->teacher, 'Initial Q1', 'GATE-1', 'easy');
        $module->questions()->attach($q1->id, ['position' => 1]);

        $newItem = [
            'question_type' => 'multiple_choice',
            'difficulty' => 'medium',
            'skill_domain' => 'algebra',
            'stem' => 'Extra question',
            'choices' => ['A' => '1', 'B' => '2', 'C' => '3', 'D' => '4'],
            'correct_choice' => 'B',
        ];

        // 1. JSON bulkStore with check_capacity=true returns 409 without mutating DB, then succeeds with confirm_over_limit=true.
        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
            'module_id' => $module->id,
            'mode' => 'insert',
            'check_capacity' => true,
            'items' => [$newItem],
        ])->assertStatus(409)
            ->assertJsonPath('status', 'confirmation_required')
            ->assertJsonPath('requires_confirmation', true);
        $this->assertSame(1, $module->questions()->count());

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
            'module_id' => $module->id,
            'mode' => 'insert',
            'check_capacity' => true,
            'confirm_over_limit' => true,
            'items' => [$newItem],
        ])->assertCreated()
            ->assertJsonCount(1, 'capacity_warnings');
        $this->assertSame(2, $module->questions()->count());

        // 2. Non-UI direct JSON call omitting check_capacity remains non-breaking (201 + capacity_warnings).
        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
            'module_id' => $module->id,
            'mode' => 'insert',
            'items' => [$newItem + ['stem' => 'Direct API Q']],
        ])->assertCreated()
            ->assertJsonCount(1, 'capacity_warnings');
        $this->assertSame(3, $module->questions()->count());

        // 3. Single attach & batchAttach gate on check_capacity=true -> 409 -> 200.
        $bankQ1 = $this->createMcqQuestion($this->teacher, 'Bank Attach 1', 'GATE-B1', 'easy');
        $bankQ2 = $this->createMcqQuestion($this->teacher, 'Bank Attach 2', 'GATE-B2', 'hard');

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.attach'), [
            'module_id' => $module->id,
            'question_id' => $bankQ1->id,
            'check_capacity' => true,
        ])->assertStatus(409)->assertJsonPath('requires_confirmation', true);
        $this->assertSame(3, $module->questions()->count());

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.attach'), [
            'module_id' => $module->id,
            'question_id' => $bankQ1->id,
            'check_capacity' => true,
            'confirm_over_limit' => true,
        ])->assertOk()->assertJsonCount(1, 'capacity_warnings');
        $this->assertSame(4, $module->questions()->count());

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.batch-attach'), [
            'module_id' => $module->id,
            'question_ids' => [$bankQ2->id],
            'check_capacity' => true,
        ])->assertStatus(409)->assertJsonPath('requires_confirmation', true);
        $this->assertSame(4, $module->questions()->count());

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.batch-attach'), [
            'module_id' => $module->id,
            'question_ids' => [$bankQ2->id],
            'check_capacity' => true,
            'confirm_over_limit' => true,
        ])->assertOk()->assertJsonCount(1, 'capacity_warnings');
        $this->assertSame(5, $module->questions()->count());

        // 4. CSV & ZIP direct import gate on check_capacity=true -> 409 -> 201.
        $csvContent = "question_type,difficulty,skill_domain,stem,choice_a_content,choice_b_content,choice_c_content,choice_d_content,correct_choice\n"
            ."multiple_choice,easy,algebra,CSV Gate Q,1,2,3,4,A\n";
        $csvFile = UploadedFile::fake()->createWithContent('gate.csv', $csvContent);

        $this->actingAs($this->teacher)->post(route('home-dashboard.questions.bulk-csv-store'), [
            'module_id' => $module->id,
            'mode' => 'insert',
            'check_capacity' => '1',
            'csv_file' => $csvFile,
        ], ['Accept' => 'application/json'])->assertStatus(409)->assertJsonPath('requires_confirmation', true);
        $this->assertSame(5, $module->questions()->count());

        $csvFile2 = UploadedFile::fake()->createWithContent('gate.csv', $csvContent);
        $this->actingAs($this->teacher)->post(route('home-dashboard.questions.bulk-csv-store'), [
            'module_id' => $module->id,
            'mode' => 'insert',
            'check_capacity' => '1',
            'confirm_over_limit' => '1',
            'csv_file' => $csvFile2,
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame(6, $module->questions()->count());

        $zipPath = tempnam(sys_get_temp_dir(), 'sat_cap_zip_').'.zip';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('questions.json', json_encode(['items' => [$newItem + ['stem' => 'ZIP Gate Q']]]));
        $zip->close();
        try {
            $zipUpload1 = new UploadedFile($zipPath, 'gate.zip', 'application/zip', null, true);
            $this->actingAs($this->teacher)->post(route('home-dashboard.questions.bulk-zip'), [
                'module_id' => $module->id,
                'mode' => 'insert',
                'check_capacity' => '1',
                'zip_file' => $zipUpload1,
            ], ['Accept' => 'application/json'])->assertStatus(409)->assertJsonPath('requires_confirmation', true);
            $this->assertSame(6, $module->questions()->count());

            $zipUpload2 = new UploadedFile($zipPath, 'gate.zip', 'application/zip', null, true);
            $this->actingAs($this->teacher)->post(route('home-dashboard.questions.bulk-zip'), [
                'module_id' => $module->id,
                'mode' => 'insert',
                'check_capacity' => '1',
                'confirm_over_limit' => '1',
                'zip_file' => $zipUpload2,
            ], ['Accept' => 'application/json'])->assertCreated();
            $this->assertSame(7, $module->questions()->count());
        } finally {
            @unlink($zipPath);
        }

        // 5. ModuleController::update shrinking total_questions below existing count warns first, then saves on override.
        $this->actingAs($this->teacher)->putJson(route('home-dashboard.modules.update', $module->id), [
            'total_questions' => 3,
            'check_capacity' => true,
        ])->assertStatus(409)->assertJsonPath('requires_confirmation', true);
        $this->assertSame(1, (int) $module->fresh()->total_questions);

        $this->actingAs($this->teacher)->putJson(route('home-dashboard.modules.update', $module->id), [
            'total_questions' => 3,
            'check_capacity' => true,
            'confirm_over_limit' => true,
        ])->assertOk()->assertJsonCount(1, 'capacity_warnings');
        $this->assertSame(3, (int) $module->fresh()->total_questions);
    }

    public function test_shared_and_foreign_questions_isolate_on_upsert_replace_and_populate_from_pool(): void
    {
        $otherTeacher = User::factory()->teacher()->create([
            'teacher_approval_status' => 'approved',
            'email_verified_at' => now(),
        ]);

        // 1. populate_from_pool attaches independent question copies.
        $poolQ = $this->createMcqQuestion($this->admin, 'Admin Pool Q', 'POOL-1', 'easy', 'A');
        [, , $adminPubMod] = $this->makeDraftMathModule($this->admin);
        $adminPubMod->update(['is_public' => true]);
        $adminPubMod->questions()->attach($poolQ->id, ['position' => 1]);

        $blueprintTest = $this->testManagement->createConfiguredTestFromBlueprint([
            'title' => 'Pool Copy Test',
            'test_type' => Test::TYPE_CUSTOM,
            'status' => 'draft',
            'break_duration_minutes' => 0,
            'populate_from_pool' => true,
            'modules' => [[
                'section_type' => Section::TYPE_MATH,
                'module_number' => 1,
                'difficulty_level' => Module::DIFFICULTY_STANDARD,
                'duration_minutes' => 15,
                'total_questions' => 1,
            ]],
        ], $this->teacher, $this->teacher->id);

        $attachedQ = $blueprintTest->sections->first()->modules->first()->questions->first();
        $this->assertNotSame($poolQ->id, $attachedQ->id);
        $this->assertSame($this->teacher->id, (int) $attachedQ->created_by);

        // 2. Legacy shared/foreign attachment isolates via copy-on-write on upsert without mutating original.
        $foreignQ = $this->createMcqQuestion($otherTeacher, 'Other Teacher Original', 'FOREIGN-1', 'medium', 'B');
        [, , $otherPubMod] = $this->makeDraftMathModule($otherTeacher);
        $otherPubMod->update(['is_public' => true]);
        $otherPubMod->questions()->attach($foreignQ->id, ['position' => 1]);
        [, , $teacherMod] = $this->makeDraftMathModule($this->teacher);
        $teacherMod->questions()->attach($foreignQ->id, ['position' => 1]);

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
            'module_id' => $teacherMod->id,
            'mode' => 'upsert',
            'items' => [[
                'question_id' => $foreignQ->id,
                'stem' => 'Teacher Local Edit',
            ]],
        ])->assertCreated();

        $this->assertSame('Other Teacher Original', $foreignQ->fresh()->stem);
        $modQuestions = $teacherMod->fresh('questions')->questions;
        $this->assertCount(1, $modQuestions);
        $this->assertNotSame($foreignQ->id, $modQuestions->first()->id);
        $this->assertSame('Teacher Local Edit', $modQuestions->first()->stem);

        // 3. replace orphan cleanup does not soft-delete a foreign-owned question.
        [, , $replaceMod] = $this->makeDraftMathModule($this->teacher);
        $foreignOrphan = $this->createMcqQuestion($otherTeacher, 'Keep Foreign Orphan', 'FOR-ORPHAN', 'easy', 'A');
        $replaceMod->questions()->attach($foreignOrphan->id, ['position' => 1]);

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
            'module_id' => $replaceMod->id,
            'mode' => 'replace',
            'items' => [[
                'question_type' => Question::TYPE_MCQ,
                'difficulty' => 'easy',
                'skill_domain' => 'algebra',
                'stem' => 'Replacement Question',
                'choices' => ['A' => '1', 'B' => '2', 'C' => '3', 'D' => '4'],
                'correct_choice' => 'A',
            ]],
        ])->assertCreated();

        $this->assertNull($foreignOrphan->fresh()->deleted_at);
    }

    public function test_batch_endpoints_preauthorize_atomically_with_zero_partial_mutations(): void
    {
        $otherTeacher = User::factory()->teacher()->create([
            'teacher_approval_status' => 'approved',
            'email_verified_at' => now(),
        ]);

        [$ownedTest, , $ownedMod] = $this->makeDraftMathModule($this->teacher);
        [$foreignTest, , $foreignMod] = $this->makeDraftMathModule($otherTeacher);
        $ownedQ = $this->createMcqQuestion($this->teacher, 'Owned Q', null, 'easy');
        $foreignQ = $this->createMcqQuestion($otherTeacher, 'Foreign Q', null, 'easy');
        $foreignMod->update(['is_public' => true]);
        $foreignMod->questions()->attach($foreignQ->id, ['position' => 1]);

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.tests.batch-status'), [
            'test_ids' => [$ownedTest->id, $foreignTest->id],
            'action' => 'archive',
        ])->assertForbidden();
        $this->assertSame('draft', $ownedTest->fresh()->status);

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.tests.batch-delete'), [
            'test_ids' => [$ownedTest->id, $foreignTest->id],
        ])->assertForbidden();
        $this->assertNull($ownedTest->fresh()->deleted_at);

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.modules.batch-delete'), [
            'module_ids' => [$ownedMod->id, $foreignMod->id],
        ])->assertForbidden();
        $this->assertNull($ownedMod->fresh()->deleted_at);

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.batch-update'), [
            'question_ids' => [$ownedQ->id, $foreignQ->id],
            'difficulty' => 'hard',
        ])->assertForbidden();
        $this->assertSame('easy', $ownedQ->fresh()->difficulty);

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.batch-delete'), [
            'question_ids' => [$ownedQ->id, $foreignQ->id],
        ])->assertForbidden();
        $this->assertNull($ownedQ->fresh()->deleted_at);

        // Non-visible foreign private question returns 404 without mutating owned row.
        $privateForeignQ = $this->createMcqQuestion($otherTeacher, 'Private Foreign Q', null, 'easy');
        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.batch-update'), [
            'question_ids' => [$ownedQ->id, $privateForeignQ->id],
            'difficulty' => 'hard',
        ])->assertNotFound();
        $this->assertSame('easy', $ownedQ->fresh()->difficulty);
    }

    public function test_batch_attach_blocks_archived_resolves_pivot_section_and_validates_move_membership(): void
    {
        [$archivedTest, , $archivedMod] = $this->makeDraftMathModule($this->teacher);
        $archivedTest->update(['status' => 'archived']);
        $q = $this->createMcqQuestion($this->teacher, 'Move Candidate', null, 'easy');

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.batch-attach'), [
            'module_id' => $archivedMod->id,
            'question_ids' => [$q->id],
        ])->assertUnprocessable();

        // Pivot-only module (section_id = null) still enforces R&W section rules.
        $rwTest = Test::create([
            'title' => 'Pivot RW Test',
            'test_type' => Test::TYPE_MODULE_ONLY,
            'status' => 'draft',
            'created_by' => $this->teacher->id,
        ]);
        $rwSection = Section::create([
            'test_id' => $rwTest->id,
            'name' => 'Reading & Writing',
            'type' => Section::TYPE_RW,
            'order' => 1,
            'created_by' => $this->teacher->id,
        ]);
        $pivotOnlyMod = Module::create([
            'section_id' => null,
            'key' => uniqid('PIVOT_RW_'),
            'module_number' => 1,
            'difficulty_level' => Module::DIFFICULTY_STANDARD,
            'duration_minutes' => 32,
            'total_questions' => 27,
            'order' => 1,
            'created_by' => $this->teacher->id,
        ]);
        $pivotOnlyMod->sections()->attach($rwSection->id);

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.batch-attach'), [
            'module_id' => $pivotOnlyMod->id,
            'question_ids' => [$q->id],
        ])->assertUnprocessable();

        // Moving a question that is not in source_module_id is rejected cleanly.
        [, , $otherSourceMod] = $this->makeDraftMathModule($this->teacher);
        [, , $destMod] = $this->makeDraftMathModule($this->teacher);
        [, , $actualOwnerMod] = $this->makeDraftMathModule($this->teacher);
        $actualOwnerMod->questions()->attach($q->id, ['position' => 1]);

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.batch-attach'), [
            'module_id' => $destMod->id,
            'source_module_id' => $otherSourceMod->id,
            'action' => 'move',
            'question_ids' => [$q->id],
        ])->assertUnprocessable();
        $this->assertSame(0, $destMod->questions()->count());
    }

    public function test_zip_media_cleanup_svg_sanitization_expired_token_and_question_bank_zip_export(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        [, , $module] = $this->makeDraftMathModule($this->teacher);
        $module->update(['total_questions' => 0]);
        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        // 1. Direct ZIP import validation failure leaves zero files in public/media.
        $badZipPath = tempnam(sys_get_temp_dir(), 'sat_bad_zip_').'.zip';
        $badZip = new ZipArchive;
        $this->assertTrue($badZip->open($badZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $badZip->addFromString('questions.json', json_encode(['items' => [[
            'question_type' => 'multiple_choice',
            'difficulty' => 'easy',
            'skill_domain' => 'algebra',
            'stem' => 'Has media [Media:chart.png] but missing choices',
        ]]]));
        $badZip->addFromString('images/chart.png', $pngBytes);
        $badZip->close();

        try {
            $this->actingAs($this->teacher)->post(route('home-dashboard.questions.bulk-zip'), [
                'module_id' => $module->id,
                'mode' => 'insert',
                'zip_file' => new UploadedFile($badZipPath, 'bad.zip', 'application/zip', null, true),
            ], ['Accept' => 'application/json'])->assertUnprocessable();
            $this->assertSame([], Storage::disk('public')->files('media'));
        } finally {
            @unlink($badZipPath);
        }

        // 2. 409 capacity confirmation writes ZIP image once, not twice.
        $module->update(['total_questions' => 1]);
        $existing = $this->createMcqQuestion($this->teacher, 'Existing', null, 'easy');
        $module->questions()->attach($existing->id, ['position' => 1]);

        $goodZipPath = tempnam(sys_get_temp_dir(), 'sat_good_zip_').'.zip';
        $goodZip = new ZipArchive;
        $this->assertTrue($goodZip->open($goodZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $goodZip->addFromString('questions.json', json_encode(['items' => [[
            'question_type' => 'multiple_choice',
            'difficulty' => 'easy',
            'skill_domain' => 'algebra',
            'stem' => 'Valid ZIP media [Media:fig.png]',
            'choices' => ['A' => '1', 'B' => '2', 'C' => '3', 'D' => '4'],
            'correct_choice' => 'A',
        ]]]));
        $goodZip->addFromString('images/fig.png', $pngBytes);
        $goodZip->close();

        try {
            $this->actingAs($this->teacher)->post(route('home-dashboard.questions.bulk-zip'), [
                'module_id' => $module->id,
                'mode' => 'insert',
                'check_capacity' => '1',
                'zip_file' => new UploadedFile($goodZipPath, 'good.zip', 'application/zip', null, true),
            ], ['Accept' => 'application/json'])->assertStatus(409);
            $this->assertCount(0, Storage::disk('public')->files('media'));

            $this->actingAs($this->teacher)->post(route('home-dashboard.questions.bulk-zip'), [
                'module_id' => $module->id,
                'mode' => 'insert',
                'check_capacity' => '1',
                'confirm_over_limit' => '1',
                'zip_file' => new UploadedFile($goodZipPath, 'good.zip', 'application/zip', null, true),
            ], ['Accept' => 'application/json'])->assertCreated();
            $this->assertCount(1, Storage::disk('public')->files('media'));
        } finally {
            @unlink($goodZipPath);
        }

        // 3. Unsafe SVG with <script> is rejected in ZIP preview/import.
        $svgZipPath = tempnam(sys_get_temp_dir(), 'sat_svg_zip_').'.zip';
        $svgZip = new ZipArchive;
        $this->assertTrue($svgZip->open($svgZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $svgZip->addFromString('questions.json', json_encode(['items' => [[
            'question_type' => 'multiple_choice',
            'difficulty' => 'easy',
            'skill_domain' => 'algebra',
            'stem' => 'Unsafe SVG [Media:xss.svg]',
            'choices' => ['A' => '1', 'B' => '2', 'C' => '3', 'D' => '4'],
            'correct_choice' => 'A',
        ]]]));
        $svgZip->addFromString('images/xss.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $svgZip->close();

        try {
            $this->actingAs($this->teacher)->post(route('home-dashboard.questions.bulk-zip'), [
                'module_id' => $module->id,
                'mode' => 'insert',
                'zip_file' => new UploadedFile($svgZipPath, 'svg.zip', 'application/zip', null, true),
            ], ['Accept' => 'application/json'])->assertUnprocessable();
        } finally {
            @unlink($svgZipPath);
        }

        // 4. Expired/invalid zip-preview-media token fails with 422 instead of persisting dead URL.
        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
            'module_id' => $module->id,
            'mode' => 'insert',
            'items' => [[
                'question_type' => 'multiple_choice',
                'difficulty' => 'easy',
                'skill_domain' => 'algebra',
                'stem' => 'Expired preview ![img](/admin/questions/zip-preview-media/expired_token_123/missing.png)',
                'choices' => ['A' => '1', 'B' => '2', 'C' => '3', 'D' => '4'],
                'correct_choice' => 'A',
            ]],
        ])->assertUnprocessable();

        // 5. Same-origin non-20-char media filename exports cleanly via Question Bank ?format=zip.
        Storage::disk('public')->put('media/custom_diagram.png', $pngBytes);
        $customQ = $this->createMcqQuestion($this->teacher, 'Diagram ![d]('.url('/media/custom_diagram.png').')', 'ZIP-BANK-1', 'easy');

        $zipRes = $this->actingAs($this->teacher)->get(route('home-dashboard.questions.export', [
            'format' => 'zip',
            'ids' => $customQ->id,
        ]));
        $zipRes->assertOk();
        $baseResponse = $zipRes->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $baseResponse);
        $exportZipPath = $baseResponse->getFile()->getPathname();

        $outZip = new ZipArchive;
        $this->assertTrue($outZip->open($exportZipPath) === true);
        $exportedJson = json_decode((string) $outZip->getFromName('questions.json'), true);
        $this->assertStringContainsString('[Media:custom_diagram.png]', $exportedJson['items'][0]['stem']);
        $this->assertSame($pngBytes, $outZip->getFromName('images/custom_diagram.png'));
        $outZip->close();
        @unlink($exportZipPath);
    }

    public function test_csv_roundtrip_preserves_irt_calibration_status_and_neutralizes_formulas(): void
    {
        [, , $module] = $this->makeDraftMathModule($this->teacher);
        $q1 = $this->createMcqQuestion($this->teacher, '=HYPERLINK("https://evil.test")', 'CSV-1', 'easy');
        $q1->update(['irt_b' => -1.2, 'irt_calibration_status' => 'provisional']);
        $spr = Question::create([
            'stem' => 'Compute -5',
            'external_id' => 'CSV-SPR',
            'question_type' => Question::TYPE_SPR,
            'difficulty' => 'medium',
            'section_type' => Section::TYPE_MATH,
            'skill_domain' => 'algebra',
            'is_pretest' => false,
            'is_complete' => true,
            'created_by' => $this->teacher->id,
        ]);
        DB::table('spr_correct_answers')->insert([
            'question_id' => $spr->id,
            'answer' => '-5',
            'answer_type' => 'exact',
            'created_at' => now(),
        ]);

        $csvRes = $this->actingAs($this->teacher)->get(route('home-dashboard.questions.export', [
            'format' => 'csv',
            'ids' => "{$q1->id},{$spr->id}",
        ]));
        $csvRes->assertOk();
        $csvBody = $csvRes->getContent();
        $this->assertStringContainsString("'=HYPERLINK", $csvBody);
        $this->assertStringContainsString(',-5,', $csvBody);

        $csvFile = UploadedFile::fake()->createWithContent('roundtrip.csv', $csvBody);
        $this->actingAs($this->teacher)->post(route('home-dashboard.questions.bulk-csv-store'), [
            'module_id' => $module->id,
            'mode' => 'insert',
            'csv_file' => $csvFile,
        ])->assertCreated();

        $byExt = $module->fresh('questions.sprCorrectAnswers')->questions->keyBy('external_id');
        $this->assertSame('=HYPERLINK("https://evil.test")', $byExt['CSV-1']->stem);
        $this->assertSame('provisional', $byExt['CSV-1']->irt_calibration_status);
        $this->assertSame('-5', $byExt['CSV-SPR']->sprCorrectAnswers->first()->answer);
    }

    public function test_manual_irt_edit_promotes_provisional_item_and_validation_hardening(): void
    {
        [, , $module] = $this->makeDraftMathModule($this->teacher);
        $q = $this->createMcqQuestion($this->teacher, 'IRT Edit Q', 'IRT-EDIT', 'easy');
        $q->update(['irt_b' => -1.2, 'irt_calibration_status' => 'provisional']);
        $module->questions()->attach($q->id, ['position' => 1]);

        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
            'module_id' => $module->id,
            'mode' => 'upsert',
            'items' => [[
                'question_id' => $q->id,
                'difficulty' => 'hard',
                'irt_b' => 0.75,
                'irt_calibration_status' => 'provisional',
            ]],
        ])->assertCreated();

        $fresh = $q->fresh();
        $this->assertSame(0.75, (float) $fresh->irt_b);
        $this->assertSame('calibrated', $fresh->irt_calibration_status);

        // start_position: 0 is rejected.
        $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
            'module_id' => $module->id,
            'mode' => 'insert',
            'start_position' => 0,
            'items' => [[
                'question_type' => Question::TYPE_MCQ,
                'difficulty' => 'easy',
                'skill_domain' => 'algebra',
                'stem' => 'Bad start pos',
                'choices' => ['A' => '1', 'B' => '2', 'C' => '3', 'D' => '4'],
                'correct_choice' => 'A',
            ]],
        ])->assertUnprocessable();

        // RecycleBinController::batchRestore masks ModelNotFoundException details.
        $this->actingAs($this->teacher)->postJson(route('home-dashboard.recycle-bin.batch-restore'), [
            'items' => [['type' => 'test', 'id' => 999999]],
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'Item not found or inaccessible.');
    }

    public function test_svg_bypass_vectors_archived_module_store_and_pivot_export_hardening(): void
    {
        Storage::fake('public');

        [$test, $section, $module] = $this->makeDraftMathModule($this->teacher);
        $tmpPaths = [];

        $makeZip = function (array $files) use (&$tmpPaths): UploadedFile {
            $tmp = tempnam(sys_get_temp_dir(), 'sat_zip_');
            $zipPath = $tmp.'.zip';
            @unlink($tmp);
            $tmpPaths[] = $zipPath;
            $zip = new ZipArchive;
            $this->assertSame(true, $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
            foreach ($files as $name => $content) {
                $zip->addFromString($name, $content);
            }
            $zip->close();

            return new UploadedFile($zipPath, 'import.zip', 'application/zip', null, true);
        };

        try {
            // 1. SVG bypass vectors rejected via bulk-zip.
            $vectors = [
                'bypass1.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><a href="java&#x09;script:alert(1)"><rect width="10" height="10"/></a></svg>',
                'bypass2.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><set attributeName="href" to="javascript:alert(1)"/></svg>',
                'bypass3.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><use href="data:image/svg+xml;base64,PHN2Zz4="/></svg>',
            ];
            foreach ($vectors as $filename => $svg) {
                $zipFile = $makeZip([
                    'data.json' => json_encode(['items' => [[
                        'question_type' => Question::TYPE_MCQ,
                        'difficulty' => 'easy',
                        'skill_domain' => 'algebra',
                        'stem' => "Check [Media:{$filename}]",
                        'choices' => ['A' => '1', 'B' => '2', 'C' => '3', 'D' => '4'],
                        'correct_choice' => 'A',
                    ]]]),
                    "images/{$filename}" => $svg,
                ]);

                $svgResp = $this->actingAs($this->teacher)->post(route('home-dashboard.questions.bulk-zip'), [
                    'module_id' => $module->id,
                    'mode' => 'insert',
                    'zip_file' => $zipFile,
                ], ['Accept' => 'application/json'])->assertUnprocessable();
                $this->assertArrayNotHasKey('zip_file', $svgResp->json('errors') ?? []);
            }

            // 2. ModuleController::store rejects creating a module in an archived test; batchUpdate 404s on soft-deleted module.
            [$archivedTest, $archivedSection] = $this->makeDraftMathModule($this->teacher);
            $archivedTest->update(['status' => 'archived']);

            $this->actingAs($this->teacher)->postJson(route('home-dashboard.modules.store'), [
                'test_id' => $archivedTest->id,
                'section_type' => 'math',
                'module_number' => 2,
                'difficulty_level' => 'standard',
                'duration_minutes' => 35,
                'total_questions' => 22,
            ])->assertUnprocessable()
                ->assertJsonPath('message', 'Archived tests cannot be edited directly.');

            $this->actingAs($this->teacher)->postJson(route('home-dashboard.modules.store'), [
                'section_id' => $archivedSection->id,
                'module_number' => 2,
                'difficulty_level' => 'standard',
                'duration_minutes' => 35,
                'total_questions' => 22,
            ])->assertUnprocessable()
                ->assertJsonPath('message', 'Archived tests cannot be edited directly.');

            $deletedModule = Module::create([
                'section_id' => $section->id,
                'created_by' => $this->teacher->id,
                'title' => 'To Delete',
                'module_number' => 2,
                'time_limit' => 35,
                'total_questions' => 22,
            ]);
            $deletedModule->delete();

            $this->actingAs($this->teacher)->postJson(route('home-dashboard.modules.batch-update'), [
                'module_ids' => [$deletedModule->id],
                'is_public' => true,
            ])->assertNotFound();

            // 3. QuestionController::batchUpdate rejects skill_subdomain when effective skill_domain is empty.
            $qNoDomain = $this->createMcqQuestion($this->teacher, 'No domain stem', null, 'easy');
            $qNoDomain->update(['skill_domain' => '', 'skill_subdomain' => null]);

            $subResp = $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.batch-update'), [
                'question_ids' => [$qNoDomain->id],
                'skill_subdomain' => 'linear_equations_in_one_variable',
            ])->assertUnprocessable();
            $this->assertStringContainsString('does not belong to domain', (string) $subResp->json('message'));

            // 4. QuestionController::batchAttach rejects action=move with source_module_id === module_id.
            $module->questions()->attach($qNoDomain->id, ['position' => 1]);
            $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.batch-attach'), [
                'action' => 'move',
                'module_id' => $module->id,
                'source_module_id' => $module->id,
                'question_ids' => [$qNoDomain->id],
            ])->assertUnprocessable();

            // 5. exportModule() on a section_modules pivot-only module resolves section_type = 'math'.
            $pivotModule = Module::create([
                'section_id' => null,
                'created_by' => $this->teacher->id,
                'title' => 'Pivot Module',
                'module_number' => 2,
                'time_limit' => 35,
                'total_questions' => 22,
            ]);
            $section->modules()->attach($pivotModule->id);

            $exportResp = $this->actingAs($this->teacher)
                ->get(route('home-dashboard.modules.export', ['id' => $pivotModule->id, 'format' => 'json']))
                ->assertOk();
            $exported = json_decode((string) $exportResp->getContent(), true);
            $this->assertSame('math', $exported['module']['section_type'] ?? null);

            // 6. Mid-batch promoteStagedPreviewMedia failure leaves zero files in public media disk.
            $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
            $validZip = $makeZip([
                'data.json' => json_encode(['items' => [[
                    'question_type' => Question::TYPE_MCQ,
                    'difficulty' => 'easy',
                    'skill_domain' => 'algebra',
                    'stem' => 'Valid [Media:ok.png]',
                    'choices' => ['A' => '1', 'B' => '2', 'C' => '3', 'D' => '4'],
                    'correct_choice' => 'A',
                ]]]),
                'images/ok.png' => $pngBytes,
            ]);

            $previewResp = $this->actingAs($this->teacher)->post(route('home-dashboard.questions.bulk-zip-preview'), [
                'module_id' => $module->id,
                'mode' => 'insert',
                'zip_file' => $validZip,
            ], ['Accept' => 'application/json'])->assertOk();

            $token = (string) $previewResp->json('data.preview_token');
            $stagedStem = (string) $previewResp->json('data.items.0.stem');
            $this->assertStringContainsString('/admin/questions/zip-preview-media/', $stagedStem);

            $this->actingAs($this->teacher)->postJson(route('home-dashboard.questions.bulk-store'), [
                'module_id' => $module->id,
                'mode' => 'insert',
                'preview_token' => $token,
                'items' => [
                    [
                        'question_type' => Question::TYPE_MCQ,
                        'difficulty' => 'easy',
                        'skill_domain' => 'algebra',
                        'stem' => $stagedStem,
                        'choices' => ['A' => '1', 'B' => '2', 'C' => '3', 'D' => '4'],
                        'correct_choice' => 'A',
                    ],
                    [
                        'question_type' => Question::TYPE_MCQ,
                        'difficulty' => 'easy',
                        'skill_domain' => 'algebra',
                        'stem' => 'Broken /admin/questions/zip-preview-media/expired_tok/missing.png',
                        'choices' => ['A' => '1', 'B' => '2', 'C' => '3', 'D' => '4'],
                        'correct_choice' => 'A',
                    ],
                ],
            ])->assertUnprocessable()
                ->assertJsonValidationErrors('preview_token');

            $this->assertSame([], Storage::disk('public')->files('media'));
        } finally {
            foreach ($tmpPaths as $tmpPath) {
                @unlink($tmpPath);
            }
        }
    }
}
