<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\RecycleBinBlockedException;
use App\Services\RecycleBinService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class RecycleBinController extends Controller
{
    public function index(Request $request, RecycleBinService $recycleBin): JsonResponse
    {
        return response()->json(['data' => $recycleBin->itemsFor($request->user())]);
    }

    public function restore(Request $request, string $type, int $id, RecycleBinService $recycleBin): JsonResponse
    {
        try {
            $recycleBin->restoreItem($type, $id, $request->user());

            return response()->json(['status' => 'success', 'message' => 'Item restored successfully.']);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => collect($e->errors())->flatten()->first() ?: $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }
    }

    public function destroy(Request $request, string $type, int $id, RecycleBinService $recycleBin): JsonResponse
    {
        $validated = $request->validate([
            'force_detach' => ['sometimes', 'boolean'],
        ]);

        try {
            $result = $recycleBin->permanentlyDeleteItem($type, $id, $request->user(), (bool) ($validated['force_detach'] ?? false));

            return response()->json([
                'status' => 'success',
                'message' => $result['message'],
                'data' => $result,
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => collect($e->errors())->flatten()->first() ?: $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        } catch (RecycleBinBlockedException $e) {
            return response()->json([
                'status' => 'blocked',
                'message' => $e->getMessage(),
                'data' => [
                    'references' => $e->references,
                    'can_force_unlink' => $recycleBin->canForceUnlinkReferences($e->references),
                ],
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Failed to permanently delete recycle-bin item.', [
                'type' => $type,
                'id' => $id,
                'exception' => $e,
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Could not permanently delete this item. Please try again.',
            ], 500);
        }
    }

    public function destroyAll(Request $request, RecycleBinService $recycleBin): JsonResponse
    {
        try {
            $result = $recycleBin->permanentlyDeleteAll($request->user());

            return response()->json([
                'status' => 'success',
                'message' => $result['message'],
                'data' => $result,
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to empty recycle bin.', ['exception' => $e]);

            return response()->json([
                'status' => 'error',
                'message' => 'Could not empty the recycle bin. Please try again.',
            ], 500);
        }
    }

    public function batchRestore(Request $request, RecycleBinService $recycleBin): JsonResponse
    {
        return $this->runBatch(
            $request,
            $recycleBin,
            ['test' => 1, 'section' => 2, 'module' => 3, 'question' => 4],
            fn (string $type, int $id) => $recycleBin->restoreItem($type, $id, $request->user()),
            'restored',
            'skipped',
            'restored_count',
            'failed',
            'Could not restore selected items.'
        );
    }

    public function batchDestroy(Request $request, RecycleBinService $recycleBin): JsonResponse
    {
        $forceDetach = (bool) ($request->validate([
            'force_detach' => ['sometimes', 'boolean'],
        ])['force_detach'] ?? false);

        return $this->runBatch(
            $request,
            $recycleBin,
            ['question' => 1, 'module' => 2, 'section' => 3, 'test' => 4],
            fn (string $type, int $id) => $recycleBin->permanentlyDeleteItem($type, $id, $request->user(), $forceDetach),
            'permanently deleted',
            'blocked',
            'deleted_count',
            'blocked',
            'Could not permanently delete selected items.'
        );
    }

    /**
     * @param  array<string, int>  $priority
     * @param  callable(string, int): mixed  $operation
     */
    private function runBatch(
        Request $request,
        RecycleBinService $recycleBin,
        array $priority,
        callable $operation,
        string $successVerb,
        string $failureLabel,
        string $countKey,
        string $errorsKey,
        string $defaultErrorMessage
    ): JsonResponse {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.type' => ['required', 'string', 'in:test,section,module,question'],
            'items.*.id' => ['required', 'integer', 'min:1'],
        ]);

        /** @var array<int, array{type: string, id: int}> $entries */
        $entries = $validated['items'];
        $sorted = collect($entries)
            ->unique(fn (array $it): string => $it['type'].':'.(int) $it['id'])
            ->sortBy(fn (array $it): int => $priority[$it['type']] ?? 9)
            ->values();

        $succeeded = 0;
        $failures = [];

        foreach ($sorted as $entry) {
            try {
                $operation($entry['type'], (int) $entry['id']);
                $succeeded++;
            } catch (ValidationException $e) {
                $msg = collect($e->errors())->flatten()->first() ?: $e->getMessage();
                $failures[] = ['type' => $entry['type'], 'id' => (int) $entry['id'], 'message' => $msg];
            } catch (RecycleBinBlockedException $e) {
                $failures[] = [
                    'type' => $entry['type'],
                    'id' => (int) $entry['id'],
                    'title' => $recycleBin->titleForTrashed($entry['type'], (int) $entry['id']),
                    'message' => $e->getMessage(),
                    'references' => $e->references,
                    'can_force_unlink' => $recycleBin->canForceUnlinkReferences($e->references),
                ];
            } catch (ModelNotFoundException) {
                $failures[] = ['type' => $entry['type'], 'id' => (int) $entry['id'], 'message' => 'Item not found or inaccessible.'];
            } catch (\Throwable $e) {
                Log::error('Recycle bin batch operation failed', ['type' => $entry['type'], 'id' => (int) $entry['id'], 'exception' => $e]);
                $failures[] = ['type' => $entry['type'], 'id' => (int) $entry['id'], 'message' => $defaultErrorMessage];
            }
        }

        if ($succeeded === 0 && $failures !== []) {
            return response()->json([
                'status' => 'error',
                'message' => $failures[0]['message'] ?: $defaultErrorMessage,
                $errorsKey => $failures,
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => "{$succeeded} item(s) {$successVerb}.".(count($failures) > 0 ? ' '.count($failures)." {$failureLabel}." : ''),
            $countKey => $succeeded,
            $errorsKey => $failures,
        ]);
    }
}
