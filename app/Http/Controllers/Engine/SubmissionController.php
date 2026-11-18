<?php

namespace App\Http\Controllers\Engine;

use App\Http\Controllers\Controller;
use App\Http\Requests\Engine\SubmitModuleRequest;
use App\Models\UserTest;
use App\Models\UserTestMergeAlias;
use App\Services\AttemptEngine;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class SubmissionController extends Controller
{
    public function __construct(private AttemptEngine $engine) {}

    public function submit(SubmitModuleRequest $request): JsonResponse
    {
        try {
            [$attempt, $module] = $this->engine->resolveActiveModule(
                (int) $request->input('user_test_id'),
                (int) $request->input('module_id'),
                $request->user()?->id,
                allowReceipt: true,
            );

            $existingReceipt = $this->engine->readyResultFor((int) $attempt->id, (int) $module->id);
            if ($existingReceipt !== null && ! isset($existingReceipt['error'])) {
                return response()->json($existingReceipt, 200);
            }

            $controllerToken = $request->header('X-Attempt-Control');
            $this->engine->assertAttemptController($attempt, $controllerToken);

            $result = $this->engine->submitModule(
                $attempt,
                $module,
                $request->input('answers', []),
                $request->input('question_times', []),
                clientTimedOut: $request->boolean('timed_out'),
                controllerToken: $controllerToken,
            );

            if (($result['status'] ?? null) === 'not_expired') {
                return response()->json([
                    'error' => 'module_not_expired',
                    'message' => 'The server confirms this module still has time remaining.',
                    'timing' => $result['timing'],
                ], 409);
            }

            if (($result['status'] ?? null) === 'in_flight') {
                return response()->json([
                    'error' => 'submission_in_progress',
                    'message' => 'Submission is processing',
                ], 409)->header('Retry-After', '2');
            }

            if (in_array($result['status'] ?? null, ['ready', 'completed'], true)) {
                $data = $result['result'];

                return response()->json($data, isset($data['error']) ? 500 : 200);
            }

            return response()->json([
                'status' => 'scoring',
                'message' => 'Scoring in progress...',
            ]);
        } catch (AuthorizationException $e) {
            return response()->json([
                'error' => 'Unauthorized submission.',
                'message' => $e->getMessage(),
            ], 403);
        } catch (ConflictHttpException $e) {
            return response()->json([
                'error' => in_array($e->getMessage(), ['controller_lost', 'practice_paused'], true)
                    ? $e->getMessage()
                    : 'module_progression_conflict',
                'message' => $e->getMessage(),
            ], 409);
        }
    }

    public function checkStatus(Request $request, string $ulid): JsonResponse
    {
        $userTest = UserTest::where('ulid', $ulid)->first();

        if ($userTest) {
            $this->authorize('view', $userTest);
            abort_if($userTest->isGuestTrialExpired(), 410, 'This guest practice trial has expired.');

            $ready = $this->engine->readyResultFor($userTest->id, (int) $request->query('module_id', 0));

            if ($ready !== null) {
                return response()->json($ready);
            }

            return response()->json([
                'status' => 'scoring',
                'message' => 'Scoring in progress...',
            ]);
        }

        $alias = UserTestMergeAlias::where('source_ulid', $ulid)->first();
        if (! $alias) {
            abort(404, 'Attempt not found.');
        }

        abort_unless($alias->canBeViewedBy($request->user(), allowExamTeacher: true), 403, 'Unauthorized attempt access.');
        abort_if($alias->isGuestTrialExpired(), 410, 'This guest practice trial has expired.');

        $moduleId = (int) $request->query('module_id', 0);
        $receipt = $alias->receiptFor($moduleId, fallbackTerminal: $moduleId <= 0);

        if ($receipt !== null) {
            return response()->json($receipt);
        }

        return response()->json([
            'status' => 'scoring',
            'message' => 'Scoring in progress...',
        ]);
    }
}
