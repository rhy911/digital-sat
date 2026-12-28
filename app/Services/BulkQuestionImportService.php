<?php

namespace App\Services;

use App\Models\AnswerChoice;
use App\Models\Module;
use App\Models\Passage;
use App\Models\Question;
use App\Models\QuestionExplanation;
use App\Models\Section;
use App\Models\Test;
use App\Support\QuestionContentRenderer;
use App\Support\QuestionMediaUrl;
use App\Support\SatTaxonomy;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

class BulkQuestionImportService
{
    private const STAGED_PREVIEW_ROOT = 'temp/import_previews';

    private TestManagementService $testManagement;

    public function __construct(?TestManagementService $testManagement = null)
    {
        $this->testManagement = $testManagement ?? app(TestManagementService::class);
    }

    /**
     * Decoupled ZIP import logic working directly on native UploadedFile and primitives.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function importZipFile(UploadedFile $file, int $moduleId = 0, int $startPosition = 1, string $mode = 'insert', array $options = []): array
    {
        $this->cleanupExpiredPreviewMedia();

        $userId = (int) (auth()->id() ?? 0);
        $stageToken = Str::random(32);

        try {
            $parsed = $this->parseZipArchive($file, [
                'mode' => $mode,
                'preview_token' => $stageToken,
                'user_id' => $userId,
            ]);

            if (! empty($parsed['media_problems'])) {
                throw ValidationException::withMessages($parsed['media_problems']);
            }

            $payload = array_merge($parsed['meta'], $options, [
                'mode' => $mode,
                'start_position' => $startPosition,
                'items' => $parsed['items'],
                'preview_token' => $stageToken,
            ]);
            if ($moduleId > 0 && empty($payload['test_id']) && empty($payload['create_new_test'])) {
                $payload['module_id'] = $moduleId;
            }

            return $this->import($payload);
        } finally {
            $this->cleanupPreviewTokens([$stageToken]);
        }
    }

    /**
     * Parse and stage a ZIP file for unified preview without mutating public/media or DB.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function previewZipFile(UploadedFile $file, array $options = []): array
    {
        $this->cleanupExpiredPreviewMedia();

        $userId = (int) (auth()->id() ?? 0);
        $previewToken = Str::random(32);

        $parsed = $this->parseZipArchive($file, [
            'mode' => $options['mode'] ?? 'insert',
            'preview_token' => $previewToken,
            'user_id' => $userId,
        ]);

        $payload = array_merge($parsed['meta'], $options, [
            'items' => $parsed['items'],
            'preview_token' => $previewToken,
        ]);

        $result = $this->preview($payload);

        if (! empty($parsed['media_problems'])) {
            foreach ($parsed['media_problems'] as $key => $messages) {
                if (preg_match('/^items\.(\d+)\./', (string) $key, $m)) {
                    $idx = (int) $m[1];
                    if (isset($result['items'][$idx])) {
                        $mergedErrors = array_values(array_unique(array_merge(
                            (array) ($result['items'][$idx]['errors'] ?? []),
                            (array) $messages
                        )));
                        $result['items'][$idx]['errors'] = $mergedErrors;
                    }
                }
            }
            $result['summary']['error_count'] = count(array_filter(
                $result['items'],
                fn (array $it): bool => ! empty($it['errors'])
            ));
        }

        $result['preview_token'] = $previewToken;

        return $result;
    }

    public function cleanupExpiredPreviewMedia(): void
    {
        try {
            if (! Storage::exists(self::STAGED_PREVIEW_ROOT)) {
                return;
            }
            $cutoff = now()->subHours(2)->getTimestamp();
            foreach (Storage::directories(self::STAGED_PREVIEW_ROOT) as $userDir) {
                foreach (Storage::directories($userDir) as $tokenDir) {
                    if (Storage::lastModified($tokenDir) < $cutoff) {
                        Storage::deleteDirectory($tokenDir);
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Failed cleaning expired preview media', ['error' => $e->getMessage()]);
        }
    }

    public function resolveStagedPreviewMediaPath(int $userId, string $token, string $filename): ?string
    {
        if (! preg_match('/\A[A-Za-z0-9_-]{8,64}\z/', $token)) {
            return null;
        }
        $safeName = basename($filename);
        if ($safeName === '' || $safeName !== $filename || str_contains($safeName, '..')) {
            return null;
        }

        $relPath = self::STAGED_PREVIEW_ROOT."/{$userId}/{$token}/{$safeName}";
        if (! Storage::exists($relPath)) {
            return null;
        }

        return Storage::path($relPath);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{items: list<array<string, mixed>>, media_problems: array<string, list<string>>, meta: array<string, mixed>}
     */
    private function parseZipArchive(UploadedFile $file, array $options = []): array
    {
        @ini_set('memory_limit', '512M');
        if (! class_exists('ZipArchive')) {
            throw new \Exception('PHP ZipArchive extension is not installed or enabled.');
        }

        $zip = new ZipArchive();
        if ($zip->open($file->getRealPath()) !== true) {
            throw ValidationException::withMessages(['zip_file' => ['Could not open ZIP file.']]);
        }

        $this->assertZipIsSafeToExtract($zip);

        $mode = $this->resolveMode($options['mode'] ?? null);
        $allowPartial = $mode !== 'insert';
        $stageToken = trim((string) ($options['preview_token'] ?? ''));
        if ($stageToken === '') {
            $stageToken = Str::random(32);
        }
        $userId = (int) ($options['user_id'] ?? auth()->id() ?? 0);

        $tempDir = 'temp/import_' . Str::random(10);
        try {
            $tempPath = $this->extractZipToTempDir($zip, $tempDir);
            $dataFiles = $this->findZipDataFiles($tempPath);

            if (empty($dataFiles)) {
                throw ValidationException::withMessages([
                    'zip_file' => ['No .json or .csv data file found in the ZIP. Files found: '.$this->describeZipContents($tempPath).'.'],
                ]);
            }

            $allItems = [];
            $mediaProblems = [];
            $meta = [];

            foreach ($dataFiles as $dataFile) {
                $parsedFile = $this->parseZipDataFileWithMeta($dataFile, $allowPartial);
                $items = $parsedFile['items'];
                if ($meta === [] && ! empty($parsedFile['meta'])) {
                    $meta = $parsedFile['meta'];
                }

                // Media is resolved relative to THIS data file's folder. The
                // offset keeps error keys aligned with the merged item list.
                $items = $this->processZipMedia($items, $dataFile['base'], count($allItems), $mediaProblems, $stageToken, $userId);
                $allItems = array_merge($allItems, $items);
            }

            return [
                'items' => $allItems,
                'media_problems' => $mediaProblems,
                'meta' => $meta,
            ];
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('ZIP Import Error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        } finally {
            Storage::deleteDirectory($tempDir);
        }
    }

    /**
     * Guard against ZIP bombs and path traversal before extracting to disk.
     */
    private function assertZipIsSafeToExtract(ZipArchive $zip): void
    {
        $maxFiles = 1000;
        $maxTotalSize = 1024 * 1024 * 200; // 200 MB
        $totalSize = 0;

        if ($zip->numFiles > $maxFiles) {
            $zip->close();
            throw ValidationException::withMessages(['zip_file' => ['ZIP file contains too many files.']]);
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) continue;

            $filename = $stat['name'];
            if (
                str_contains($filename, "\0")
                || str_contains($filename, '..')
                || str_starts_with($filename, '/')
                || str_starts_with($filename, '\\')
                || preg_match('/^[A-Za-z]:/', $filename)
            ) {
                $zip->close();
                throw ValidationException::withMessages(['zip_file' => ['ZIP file contains invalid paths (path traversal risk).']]);
            }

            $totalSize += $stat['size'];
        }

        if ($totalSize > $maxTotalSize) {
            $zip->close();
            throw ValidationException::withMessages(['zip_file' => ['ZIP file uncompressed size is too large.']]);
        }
    }

    private function extractZipToTempDir(ZipArchive $zip, string $tempDir): string
    {
        Storage::makeDirectory($tempDir);
        $tempPath = Storage::path($tempDir);
        $realTempPath = realpath($tempPath);
        $maxTotalSize = 1024 * 1024 * 200; // 200 MB actual decompressed cap
        $writtenBytes = 0;

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    continue;
                }

                $entryName = str_replace('\\', '/', (string) $stat['name']);
                if ($entryName === '' || str_ends_with($entryName, '/')) {
                    continue;
                }

                $destPath = $tempPath.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, ltrim($entryName, '/'));
                $parentDir = dirname($destPath);
                if (is_file($parentDir) || (! is_dir($parentDir) && ! @mkdir($parentDir, 0775, true))) {
                    throw ValidationException::withMessages([
                        'zip_file' => ['The ZIP file could not be extracted. It may contain conflicting paths or be corrupt.'],
                    ]);
                }

                $realParent = realpath($parentDir);
                if ($realTempPath === false || $realParent === false || ($realParent !== $realTempPath && ! str_starts_with($realParent, $realTempPath.DIRECTORY_SEPARATOR))) {
                    throw ValidationException::withMessages([
                        'zip_file' => ['ZIP file contains invalid paths (path traversal risk).'],
                    ]);
                }

                if (is_dir($destPath)) {
                    throw ValidationException::withMessages([
                        'zip_file' => ['The ZIP file could not be extracted. It may contain conflicting paths or be corrupt.'],
                    ]);
                }

                $stream = $zip->getStream($stat['name']);
                $out = null;
                try {
                    $out = $stream !== false ? @fopen($destPath, 'wb') : false;
                    if ($stream === false || $out === false) {
                        // A server path in the message would leak infrastructure detail and
                        // tells the teacher nothing; a corrupt archive is the usual cause.
                        throw ValidationException::withMessages([
                            'zip_file' => ['The ZIP file could not be extracted. It may be corrupt — try re-creating the archive.'],
                        ]);
                    }

                    while (! feof($stream)) {
                        $chunk = fread($stream, 65536);
                        if ($chunk === false) {
                            throw ValidationException::withMessages([
                                'zip_file' => ['The ZIP file could not be extracted. It may be corrupt — try re-creating the archive.'],
                            ]);
                        }
                        $writtenBytes += strlen($chunk);
                        if ($writtenBytes > $maxTotalSize) {
                            throw ValidationException::withMessages(['zip_file' => ['ZIP file uncompressed size is too large.']]);
                        }
                        if ($chunk !== '') {
                            fwrite($out, $chunk);
                        }
                    }
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                    if (is_resource($out)) {
                        fclose($out);
                    }
                }
            }
        } finally {
            $zip->close();
        }

        return $tempPath;
    }

    /**
     * Recursively find every .json/.csv data file inside the extracted ZIP, skipping
     * hidden files and macOS resource-fork junk.
     *
     * @return list<array{path: string, base: string, ext: string}>
     */
    private function findZipDataFiles(string $tempPath): array
    {
        $dataFiles = [];
        $allFiles = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($tempPath, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($allFiles as $fileItem) {
            if (str_starts_with($fileItem->getFilename(), '.') || str_contains($fileItem->getPathname(), '__MACOSX')) {
                continue;
            }

            if (preg_match('/\.(json|csv)$/i', $fileItem->getFilename())) {
                $dataFiles[] = [
                    'path' => $fileItem->getPathname(),
                    'base' => $fileItem->getPath(),
                    'ext' => strtolower($fileItem->getExtension()),
                ];
            }
        }

        return $dataFiles;
    }

    /**
     * Parse one JSON or CSV data file (as found by findZipDataFiles) into a flat list of item arrays.
     */
    /**
     * A short, human-readable listing of what the ZIP actually contained, so
     * "no data file found" can point at the likely mistake (a nested folder, a
     * .txt instead of .json) instead of leaving the teacher guessing.
     */
    private function describeZipContents(string $tempPath): string
    {
        $names = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($tempPath, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (count($names) >= 12) {
                $names[] = '…';
                break;
            }
            $names[] = ltrim(str_replace([$tempPath, '\\'], ['', '/'], $file->getPathname()), '/');
        }

        return $names === [] ? '(the ZIP is empty)' : implode(', ', $names);
    }

    /**
     * @param  array<string, mixed>  $dataFile
     * @return array{items: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    private function parseZipDataFileWithMeta(array $dataFile, bool $allowPartial = false): array
    {
        $name = basename($dataFile['path']);
        $raw = file_get_contents($dataFile['path']);

        if ($raw === false || trim($raw) === '') {
            throw ValidationException::withMessages([
                'zip_file' => ["{$name} is empty."],
            ]);
        }

        if ($dataFile['ext'] === 'json') {
            $decoded = json_decode($raw, true);

            // Used to be logged and swallowed, which turned a one-character typo
            // into "No valid question items found in ZIP data files."
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw ValidationException::withMessages([
                    'zip_file' => [sprintf(
                        '%s is not valid JSON (%s). A common cause is LaTeX written with a single backslash: write "\\\\frac", not "\\frac".',
                        $name,
                        json_last_error_msg()
                    )],
                ]);
            }

            $items = $this->extractItemsFromDecodedJson($decoded);

            if ($items === []) {
                throw ValidationException::withMessages([
                    'zip_file' => ["{$name} parsed as JSON but contains no questions. Expected {\"items\": [ ... ]}."],
                ]);
            }

            $meta = [];
            if (is_array($decoded)) {
                foreach (['module', 'mode'] as $metaKey) {
                    if (isset($decoded[$metaKey])) {
                        $meta[$metaKey] = $decoded[$metaKey];
                    }
                }
            }

            return ['items' => $items, 'meta' => $meta];
        }

        try {
            $items = $this->parseCsvToItems($raw, false, $allowPartial);
        } catch (ValidationException $e) {
            // The CSV service reports against a `csv_file` field that does not
            // exist on the ZIP form, so its messages never reached the teacher.
            throw ValidationException::withMessages([
                'zip_file' => array_map(
                    fn (string $message): string => "{$name}: {$message}",
                    collect($e->errors())->flatten()->all()
                ),
            ]);
        }

        if ($items === []) {
            throw ValidationException::withMessages([
                'zip_file' => ["{$name} contains no data rows below the header."],
            ]);
        }

        return ['items' => $items, 'meta' => []];
    }

    /**
     * Locate the question-item list inside a decoded JSON payload, which may arrive as
     * {"items": [...]}, a bare list, a single question object, or a list nested under an
     * unknown key — teachers paste AI-generated JSON in whatever shape came out.
     */
    /**
     * @return list<mixed>
     */
    private function extractItemsFromDecodedJson(mixed $decoded): array
    {
        if (isset($decoded['items']) && is_array($decoded['items'])) {
            return $decoded['items'];
        }

        if (!is_array($decoded) || empty($decoded)) {
            return [];
        }

        if (array_is_list($decoded)) {
            return $decoded;
        }

        if (isset($decoded['stem'])) {
            return [$decoded];
        }

        // Fallback: search for any key that contains a list of question-shaped items
        foreach ($decoded as $val) {
            if (is_array($val) && array_is_list($val) && !empty($val) && (isset($val[0]['stem']) || isset($val[0]['question_number']))) {
                return $val;
            }
        }

        return [];
    }

    /**
     * Resolve every [Media:name.ext] placeholder against the files shipped in the
     * ZIP, storing either into public/media or temporary staged preview storage.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, list<string>>  $problems
     * @return list<array<string, mixed>>
     */
    private function processZipMedia(
        array $items,
        string $basePath,
        int $indexOffset,
        array &$problems,
        string $stageToken,
        int $userId = 0
    ): array {
        $validExtensions = ['png', 'jpg', 'jpeg', 'gif', 'svg', 'webp'];
        $stagedMap = [];

        $processString = function ($str, string $itemKey, string $fieldLabel) use ($basePath, $validExtensions, $stageToken, $userId, &$problems, &$stagedMap) {
            if (! $str || ! is_string($str)) {
                return $str;
            }

            return preg_replace_callback('/\[Media:([^\]]+)\]/i', function ($matches) use ($basePath, $validExtensions, $stageToken, $userId, $itemKey, $fieldLabel, &$problems, &$stagedMap) {
                $filename = basename(trim($matches[1]));
                $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

                if (! in_array($ext, $validExtensions, true)) {
                    $problems[$itemKey][] = sprintf(
                        '%s: "%s" is not a supported image type. Allowed: %s.',
                        $fieldLabel,
                        $filename,
                        implode(', ', $validExtensions)
                    );

                    return $matches[0];
                }

                $foundSrc = null;
                $searchPaths = [
                    $basePath . '/' . $filename,
                    $basePath . '/images/' . $filename,
                ];

                foreach ($searchPaths as $path) {
                    if (file_exists($path)) {
                        $foundSrc = $path;
                        break;
                    }
                }

                if (! $foundSrc) {
                    $problems[$itemKey][] = sprintf(
                        '%s: image "%s" is referenced but not present in the ZIP. Put it next to the data file or in an images/ folder.',
                        $fieldLabel,
                        $filename
                    );

                    return $matches[0];
                }

                $content = file_get_contents($foundSrc);
                if ($content === false) {
                    $problems[$itemKey][] = sprintf('%s: image "%s" could not be read from the ZIP.', $fieldLabel, $filename);

                    return $matches[0];
                }

                if ($ext === 'svg') {
                    if (preg_match('/<!(?:DOCTYPE|ENTITY)/i', $content)) {
                        $problems[$itemKey][] = sprintf('%s: SVG "%s" contains unsupported DOCTYPE or ENTITY declarations.', $fieldLabel, $filename);

                        return $matches[0];
                    }
                    $dom = new \DOMDocument();
                    $prev = libxml_use_internal_errors(true);
                    $loaded = $dom->loadXML($content, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
                    libxml_clear_errors();
                    libxml_use_internal_errors($prev);

                    if (! $loaded || ! $dom->documentElement || strtolower($dom->documentElement->tagName) !== 'svg') {
                        $problems[$itemKey][] = sprintf('%s: SVG "%s" is malformed or invalid XML.', $fieldLabel, $filename);

                        return $matches[0];
                    }
                    $blockedSvgTags = ['script', 'foreignobject', 'iframe', 'object', 'embed', 'animate', 'set', 'animatetransform', 'animatemotion', 'handler', 'meta'];
                    $svgUnsafe = false;
                    foreach ($dom->getElementsByTagName('*') as $el) {
                        $tag = strtolower($el->localName ?: $el->nodeName);
                        if (in_array($tag, $blockedSvgTags, true)) {
                            $svgUnsafe = true;
                            break;
                        }
                        foreach ($el->attributes as $attr) {
                            $attrName = strtolower($attr->localName ?: $attr->nodeName);
                            if (str_starts_with($attrName, 'on')) {
                                $svgUnsafe = true;
                                break 2;
                            }
                            if (in_array($attrName, ['href', 'src'], true)) {
                                $cleanVal = strtolower((string) preg_replace('/[\x00-\x20]+/', '', (string) $attr->nodeValue));
                                if (str_starts_with($cleanVal, 'javascript:') || str_starts_with($cleanVal, 'vbscript:') || str_starts_with($cleanVal, 'data:')) {
                                    $svgUnsafe = true;
                                    break 2;
                                }
                            }
                        }
                    }
                    if ($svgUnsafe) {
                        $problems[$itemKey][] = sprintf('%s: SVG "%s" contains unsafe scripts or event handlers.', $fieldLabel, $filename);

                        return $matches[0];
                    }
                    $canonicalExt = 'svg';
                } else {
                    $finfo = new \finfo(FILEINFO_MIME_TYPE);
                    $detectedMime = $finfo->buffer($content);
                    $rasterMimeMap = [
                        'image/png' => ['png'],
                        'image/jpeg' => ['jpg', 'jpeg'],
                        'image/gif' => ['gif'],
                        'image/webp' => ['webp'],
                    ];
                    if (! isset($rasterMimeMap[$detectedMime]) || ! in_array($ext, $rasterMimeMap[$detectedMime], true)) {
                        $problems[$itemKey][] = sprintf('%s: image "%s" has invalid or mismatched content type.', $fieldLabel, $filename);

                        return $matches[0];
                    }
                    $canonicalExt = $ext === 'jpeg' ? 'jpg' : $ext;
                }

                if (! isset($stagedMap[$foundSrc])) {
                    $newName = Str::random(20).'.'.$canonicalExt;
                    $stageDir = self::STAGED_PREVIEW_ROOT."/{$userId}/{$stageToken}";
                    Storage::makeDirectory($stageDir);
                    Storage::put("{$stageDir}/{$newName}", $content);
                    $stagedMap[$foundSrc] = "/admin/questions/zip-preview-media/{$stageToken}/{$newName}";
                }

                return "![]({$stagedMap[$foundSrc]})";
            }, $str);
        };

        foreach ($items as $index => $item) {
            $itemKey = 'items.' . ($indexOffset + $index) . '.media';
            $label = 'Question ' . ($indexOffset + $index + 1);
            $items[$index] = $this->mapItemTextFields(
                $item,
                fn (string $text, string $fieldLabel): string => (string) $processString($text, $itemKey, "{$label} {$fieldLabel}")
            );
        }

        return $items;
    }

    /**
     * Apply a string transform across every authored text field on an import item.
     *
     * @param  array<string, mixed>  $item
     * @param  callable(string, string): string  $transform
     * @return array<string, mixed>
     */
    private function mapItemTextFields(array $item, callable $transform): array
    {
        if (isset($item['stem']) && is_string($item['stem'])) {
            $item['stem'] = $transform($item['stem'], 'stem');
        }

        if (isset($item['passage'])) {
            if (is_string($item['passage'])) {
                $item['passage'] = $transform($item['passage'], 'passage');
            } elseif (is_array($item['passage']) && isset($item['passage']['content']) && is_string($item['passage']['content'])) {
                $item['passage']['content'] = $transform($item['passage']['content'], 'passage');
            }
        }

        foreach (['explanation', 'rationale_a', 'rationale_b', 'rationale_c', 'rationale_d', 'strategy_tip', 'common_mistakes', 'spr_hint'] as $field) {
            if (isset($item[$field]) && is_string($item[$field])) {
                $item[$field] = $transform($item[$field], $field);
            }
        }

        if (isset($item['choices']) && is_array($item['choices'])) {
            foreach ($item['choices'] as $choiceKey => $choice) {
                $choiceLabel = is_array($choice) ? (string) ($choice['label'] ?? $choiceKey) : (string) $choiceKey;
                if (is_array($choice) && isset($choice['content']) && is_string($choice['content'])) {
                    $item['choices'][$choiceKey]['content'] = $transform($choice['content'], "choice {$choiceLabel}");
                } elseif (is_string($choice)) {
                    $item['choices'][$choiceKey] = $transform($choice, "choice {$choiceLabel}");
                }
            }
        }

        return $item;
    }

    /**
     * Promote temporary staged ZIP preview images into storage/app/public/media on final confirm.
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: array<string, mixed>, 1: list<string>, 2: list<string>}
     */
    private function promoteStagedPreviewMedia(array $payload): array
    {
        $userId = (int) (auth()->id() ?? 0);
        $promotedMap = [];
        $promotedFiles = [];
        $tokensUsed = [];
        if (! empty($payload['preview_token']) && is_string($payload['preview_token'])) {
            $tokensUsed[$payload['preview_token']] = true;
        }

        $rewrite = function (mixed $value) use ($userId, &$promotedMap, &$promotedFiles, &$tokensUsed): mixed {
            if (! is_string($value) || $value === '' || ! str_contains($value, '/admin/questions/zip-preview-media/')) {
                return $value;
            }

            return preg_replace_callback(
                '/\/admin\/questions\/zip-preview-media\/([A-Za-z0-9_-]{8,64})\/([A-Za-z0-9._-]+)/',
                function (array $m) use ($userId, &$promotedMap, &$promotedFiles, &$tokensUsed): string {
                    $token = $m[1];
                    $filename = $m[2];
                    $key = $token.'/'.$filename;
                    $tokensUsed[$token] = true;

                    if (! isset($promotedMap[$key])) {
                        $srcPath = $this->resolveStagedPreviewMediaPath($userId, $token, $filename);
                        if ($srcPath === null || ! is_file($srcPath)) {
                            throw ValidationException::withMessages([
                                'preview_token' => ['Staged ZIP preview media expired or is unavailable. Please re-preview the ZIP file before importing.'],
                            ]);
                        }
                        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
                        $newName = Str::random(20).($ext !== '' ? '.'.$ext : '');
                        if (! Storage::disk('public')->exists('media')) {
                            Storage::disk('public')->makeDirectory('media');
                        }
                        $bytes = file_get_contents($srcPath);
                        if ($bytes === false) {
                            throw ValidationException::withMessages([
                                'preview_token' => ['Staged ZIP preview media could not be read. Please re-preview the ZIP file before importing.'],
                            ]);
                        }
                        $relMediaPath = 'media/'.$newName;
                        Storage::disk('public')->put($relMediaPath, $bytes);
                        $promotedFiles[] = $relMediaPath;
                        $promotedMap[$key] = '/media/'.$newName;
                    }

                    return $promotedMap[$key];
                },
                $value
            );
        };

        $items = (array) ($payload['items'] ?? []);
        try {
            foreach ($items as $i => $item) {
                if (! is_array($item)) {
                    continue;
                }
                $items[$i] = $this->mapItemTextFields(
                    $item,
                    fn (string $text): string => (string) $rewrite($text)
                );
            }
        } catch (\Throwable $e) {
            foreach ($promotedFiles as $relPath) {
                Storage::disk('public')->delete($relPath);
            }
            throw $e;
        }
        $payload['items'] = $items;

        return [$payload, array_keys($tokensUsed), $promotedFiles];
    }

    /** @param list<string> $tokens */
    private function cleanupPreviewTokens(array $tokens): void
    {
        $userId = (int) (auth()->id() ?? 0);
        foreach ($tokens as $token) {
            if (preg_match('/\A[A-Za-z0-9_-]{8,64}\z/', $token)) {
                Storage::deleteDirectory(self::STAGED_PREVIEW_ROOT."/{$userId}/{$token}");
            }
        }
    }

    /**
     * Build the bulk-import payload from JSON body, multipart JSON file, or merged form fields.
     *
     * @return array<string, mixed>
     */
    public function buildPayloadFromRequest(Request $request): array
    {
        if ($request->hasFile('json_file')) {
            $request->validate(['json_file' => 'required|file|max:5120']);
            $file = $request->file('json_file');
            $raw = (string) file_get_contents($file->getRealPath());
            $decoded = json_decode($raw, true);
            if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
                throw ValidationException::withMessages(['json_file' => ['Invalid JSON.']]);
            }
            $payload = $decoded;
        } else {
            $payload = $request->all();
        }

        // Preserve explicit request controls over file wrapper metadata.
        foreach ([
            'module_id', 'start_position', 'mode', 'test_id',
            'create_new_test', 'new_test_title', 'new_test_type',
            'section_type', 'module_number', 'difficulty_level', 'preview_token',
            'check_capacity', 'confirm_over_limit',
        ] as $key) {
            if ($request->filled($key) || $request->has($key)) {
                $payload[$key] = $request->input($key);
            }
        }

        if ($request->filled('module_id') && ! $request->filled('test_id') && ! $request->boolean('create_new_test')) {
            unset($payload['test_id'], $payload['create_new_test'], $payload['new_test_title'], $payload['new_test_type']);
        } elseif ($request->boolean('create_new_test')) {
            unset($payload['module_id'], $payload['test_id']);
        } elseif ($request->filled('test_id')) {
            unset($payload['module_id'], $payload['create_new_test']);
        }

        return $this->buildPayloadFromArray($payload);
    }

    /**
     * Standardize and build payload from native array, decoupled from HTTP Request.
     *
     * @param  array<mixed>  $payload
     * @return array<string, mixed>
     */
    public function buildPayloadFromArray(array $payload): array
    {
        if (isset($payload['stem']) && ! isset($payload['items'])) {
            $payload = ['items' => [$payload]];
        } elseif (array_is_list($payload) && isset($payload[0]) && is_array($payload[0])) {
            $payload = ['items' => $payload];
        }

        // Parse string module descriptors ("Reading and Writing: Module 1 (Hard)") into routing metadata without guessing DB IDs.
        if (! empty($payload['items']) && is_array($payload['items'])) {
            $defaultModuleStr = is_string($payload['module'] ?? null) ? $payload['module'] : null;
            foreach ($payload['items'] as $idx => $item) {
                if (! is_array($item)) {
                    continue;
                }
                $desc = is_string($item['module'] ?? null) ? $item['module'] : $defaultModuleStr;
                if ($desc !== null && $desc !== '' && empty($item['section_type'])) {
                    $parsed = $this->parseModuleDescriptor($desc);
                    if ($parsed !== null) {
                        $payload['items'][$idx] = array_merge($parsed, $item);
                    }
                }
            }
        }

        return $payload;
    }

    /** @return array{section_type: string, module_number: int, difficulty_level: string}|null */
    private function parseModuleDescriptor(?string $descriptor): ?array
    {
        if ($descriptor === null || trim($descriptor) === '') {
            return null;
        }

        $parts = explode(':', $descriptor, 2);
        $sectionType = $this->normalizeSectionType($parts[0]);
        if ($sectionType === null) {
            return null;
        }

        $rest = strtolower($parts[1] ?? '');
        $moduleNumber = 1;
        if (preg_match('/(\d+)/', $rest, $m)) {
            $moduleNumber = max(1, (int) $m[1]);
        }

        $difficultyLevel = Module::DIFFICULTY_STANDARD;
        if (str_contains($rest, 'hard')) {
            $difficultyLevel = Module::DIFFICULTY_HARD;
        } elseif (str_contains($rest, 'easy')) {
            $difficultyLevel = Module::DIFFICULTY_EASY;
        }

        return [
            'section_type' => $sectionType,
            'module_number' => $moduleNumber,
            'difficulty_level' => $difficultyLevel,
        ];
    }

    private function normalizeSectionType(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        return match (strtolower(trim($raw))) {
            'reading_writing', 'reading and writing', 'reading & writing', 'r&w', 'rw' => Section::TYPE_RW,
            'math', 'mathematics' => Section::TYPE_MATH,
            default => null,
        };
    }

    /**
     * Validate and import questions into a module (or delegate to test-scope import).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function import(array $payload): array
    {
        if (empty($payload['module_id']) && (! empty($payload['test_id']) || ! empty($payload['create_new_test']))) {
            return $this->importForTest($payload);
        }

        $mode = $this->resolveMode($payload['mode'] ?? null);
        $validated = $this->validate($payload);
        $module = Module::with(['section.test', 'sections.test'])->findOrFail($validated['module_id']);
        foreach ($this->testManagement->attachedTestsForModule($module) as $attachedTest) {
            if ($attachedTest->hasImmutableContent()) {
                throw ValidationException::withMessages(['module_id' => 'Published versions are immutable.']);
            }
            if ($attachedTest->status === 'archived') {
                throw ValidationException::withMessages(['module_id' => 'Archived tests cannot be edited directly.']);
            }
        }

        $currentCount = $module->questions()->count();
        $projectedCount = $this->projectedModuleCount($currentCount, $validated['items'], $mode);
        $warning = $this->testManagement->moduleCapacityWarning($module, $currentCount, $projectedCount);
        $capacityWarnings = $warning !== null ? [$warning] : [];

        if ($this->needsCapacityConfirmation($payload, $capacityWarnings)) {
            return [
                'requires_confirmation' => true,
                'capacity_warnings' => $capacityWarnings,
                'mode' => $mode,
            ];
        }

        [$promotedPayload, $tokensToClean, $promotedFiles] = $this->promoteStagedPreviewMedia([
            'items' => $validated['items'],
            'preview_token' => $payload['preview_token'] ?? null,
        ]);

        $startPos = max(1, (int) ($validated['start_position'] ?? 1));
        try {
            $result = DB::transaction(fn (): array => $this->persistModuleItems($module, $promotedPayload['items'], $mode, $startPos));
        } catch (\Throwable $e) {
            foreach ($promotedFiles as $relPath) {
                Storage::disk('public')->delete($relPath);
            }
            throw $e;
        }
        $result['capacity_warnings'] = $capacityWarnings;

        $this->testManagement->markModuleTestDirty($module);
        $this->cleanupPreviewTokens($tokensToClean);

        return $result;
    }

    /**
     * Whole-test import or re-import: routes items by (section_type, module_number, difficulty_level),
     * auto-creating missing draft sections/modules when targeting a draft or new test.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function importForTest(array $payload): array
    {
        $mode = $this->resolveMode($payload['mode'] ?? null);
        $startPos = max(1, (int) ($payload['start_position'] ?? 1));
        $rawItems = array_values((array) ($payload['items'] ?? []));

        if ($rawItems === []) {
            throw ValidationException::withMessages(['items' => ['No questions found to import.']]);
        }

        $createNew = filter_var($payload['create_new_test'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $test = null;
        if (! $createNew) {
            if (empty($payload['test_id'])) {
                throw ValidationException::withMessages(['test_id' => ['Select a target test or create a new draft test.']]);
            }
            $test = Test::with('sections.modules')->findOrFail((int) $payload['test_id']);
            if ($test->hasImmutableContent()) {
                throw ValidationException::withMessages(['test_id' => ['Published versions are immutable.']]);
            }
            if ($test->status === 'archived') {
                throw ValidationException::withMessages(['test_id' => ['Archived tests cannot be edited directly.']]);
            }
        } else {
            $title = trim((string) ($payload['new_test_title'] ?? ''));
            if ($title === '') {
                throw ValidationException::withMessages(['new_test_title' => ['Enter a title for the new draft test.']]);
            }
        }

        $grouped = $this->groupItemsByModuleDescriptor($rawItems, $payload, false);
        $bucketPlans = $this->prepareWholeTestBuckets($test, $grouped['groups'], $mode, false);
        $capacityWarnings = $bucketPlans['capacity_warnings'];

        if ($this->needsCapacityConfirmation($payload, $capacityWarnings)) {
            return [
                'requires_confirmation' => true,
                'capacity_warnings' => $capacityWarnings,
                'mode' => $mode,
            ];
        }

        [$payload, $tokensToClean, $promotedFiles] = $this->promoteStagedPreviewMedia($payload);
        $grouped = $this->groupItemsByModuleDescriptor(array_values((array) ($payload['items'] ?? [])), $payload, false);
        $groups = $grouped['groups'];

        $summary = [
            'test_id' => null,
            'question_ids' => [],
            'created_ids' => [],
            'updated_ids' => [],
            'removed_ids' => [],
            'passages_created' => 0,
            'modules_touched' => 0,
            'capacity_warnings' => $capacityWarnings,
        ];

        try {
            DB::transaction(function () use ($createNew, $payload, $test, $groups, $mode, $startPos, &$summary): void {
                if ($createNew) {
                    $draftTitle = trim((string) $payload['new_test_title']);
                    $draftType = (string) ($payload['new_test_type'] ?? 'full_length');
                    if (in_array($draftType, [Test::TYPE_SECTION_ONLY, Test::TYPE_CUSTOM], true)) {
                        $test = Test::create([
                            'title' => $draftTitle,
                            'test_type' => $draftType,
                            'status' => 'draft',
                            'is_public' => false,
                            'created_by' => auth()->id(),
                        ]);
                        $this->testManagement->ensureFamilyForTest($test);
                    } else {
                        $test = $this->testManagement->generateFullSatStructure($draftTitle, $draftType, auth()->id());
                    }
                    $test->load('sections.modules');
                }

                /** @var Test $targetTest */
                $targetTest = $test;
                $summary['test_id'] = $targetTest->id;

                foreach ($groups as $group) {
                    $module = $this->findOrCreateModuleInTest(
                        $targetTest,
                        $group['section_type'],
                        $group['module_number'],
                        $group['difficulty_level']
                    );

                    $prepared = $this->prepareModuleItems($module, $group['items'], $mode, $group['indexes'], false);
                    $res = $this->persistModuleItems($module, $prepared['items'], $mode, $startPos);

                    $summary['question_ids'] = array_merge($summary['question_ids'], $res['question_ids']);
                    $summary['created_ids'] = array_merge($summary['created_ids'], $res['created_ids']);
                    $summary['updated_ids'] = array_merge($summary['updated_ids'], $res['updated_ids']);
                    $summary['removed_ids'] = array_merge($summary['removed_ids'], $res['removed_ids']);
                    $summary['passages_created'] += (int) $res['passages_created'];
                    $summary['modules_touched']++;
                }

                $targetTest->refreshTotalDuration();
                $this->testManagement->markDraftDirty($targetTest);
            });
        } catch (\Throwable $e) {
            foreach ($promotedFiles as $relPath) {
                Storage::disk('public')->delete($relPath);
            }
            throw $e;
        }

        $this->cleanupPreviewTokens($tokensToClean);

        return $summary;
    }

    /**
     * Unified non-destructive preview for module or whole-test scope across JSON, CSV, and ZIP.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function preview(array $payload): array
    {
        $payload = $this->buildPayloadFromArray($payload);
        $mode = $this->resolveMode($payload['mode'] ?? null);
        $rawItems = array_values((array) ($payload['items'] ?? []));

        if ($rawItems === []) {
            throw ValidationException::withMessages(['items' => ['No questions found to preview.']]);
        }

        $isTestScope = ! empty($payload['test_id']) || filter_var($payload['create_new_test'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (! $isTestScope) {
            if (empty($payload['module_id'])) {
                throw ValidationException::withMessages(['module_id' => ['Choose a destination module before previewing.']]);
            }
            $module = Module::with(['section', 'sections'])->findOrFail((int) $payload['module_id']);
            $indexes = array_keys($rawItems);
            $prepared = $this->prepareModuleItems($module, $rawItems, $mode, $indexes, true);
            $currentCount = $module->questions()->count();
            $projected = $this->projectedModuleCount($currentCount, $prepared['items'], $mode);
            $warning = $this->testManagement->moduleCapacityWarning($module, $currentCount, $projected);
            $capacityWarnings = $warning !== null ? [$warning] : [];

            return [
                'target_scope' => 'module',
                'module_id' => $module->id,
                'test_id' => null,
                'mode' => $mode,
                'preview_token' => $payload['preview_token'] ?? null,
                'items' => $prepared['items'],
                'summary' => $this->buildPreviewSummary($prepared['items'], $prepared['remove_count'], $capacityWarnings),
            ];
        }

        $createNew = filter_var($payload['create_new_test'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $test = null;
        if (! $createNew && ! empty($payload['test_id'])) {
            $test = Test::with('sections.modules')->findOrFail((int) $payload['test_id']);
        }

        $itemsOut = array_fill(0, count($rawItems), []);
        $grouped = $this->groupItemsByModuleDescriptor($rawItems, $payload, true);
        foreach ($grouped['invalid_items'] as $idx => $invalidItem) {
            $itemsOut[$idx] = $invalidItem;
        }

        $bucketPlans = $this->prepareWholeTestBuckets($test, $grouped['groups'], $mode, true);
        foreach ($bucketPlans['items_out'] as $globalIdx => $itemResult) {
            $itemsOut[$globalIdx] = $itemResult;
        }

        return [
            'target_scope' => 'test',
            'module_id' => null,
            'test_id' => $test?->id,
            'mode' => $mode,
            'preview_token' => $payload['preview_token'] ?? null,
            'items' => $itemsOut,
            'summary' => $this->buildPreviewSummary($itemsOut, $bucketPlans['remove_count'], $bucketPlans['capacity_warnings']),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function validate(array $payload): array
    {
        $payload = $this->buildPayloadFromArray($payload);
        $mode = $this->resolveMode($payload['mode'] ?? null);

        Validator::make(
            $payload,
            [
                'module_id' => 'required|exists:modules,id',
                'start_position' => 'nullable|integer|min:1',
                'mode' => 'nullable|in:insert,upsert,replace',
                'items' => 'required|array|min:1',
            ],
            $this->bulkItemValidationMessages(),
            $this->bulkItemAttributeNames($payload)
        )->validate();

        $module = Module::with(['section', 'sections'])->findOrFail((int) $payload['module_id']);
        $rawItems = array_values((array) $payload['items']);
        $prepared = $this->prepareModuleItems($module, $rawItems, $mode, array_keys($rawItems), false);

        return [
            'module_id' => $module->id,
            'start_position' => isset($payload['start_position']) ? (int) $payload['start_position'] : 1,
            'mode' => $mode,
            'items' => $prepared['items'],
        ];
    }

    private function resolveMode(mixed $mode): string
    {
        return in_array($mode, ['insert', 'upsert', 'replace'], true) ? (string) $mode : 'insert';
    }

    private function normalizeDifficultyLevel(mixed $level): string
    {
        $val = strtolower(trim((string) $level));

        return in_array($val, [Module::DIFFICULTY_STANDARD, Module::DIFFICULTY_EASY, Module::DIFFICULTY_HARD], true)
            ? $val
            : Module::DIFFICULTY_STANDARD;
    }

    /**
     * @param  list<array<string, mixed>>  $preparedItems
     */
    private function projectedModuleCount(int $currentCount, array $preparedItems, string $mode): int
    {
        if ($mode === 'replace') {
            return count($preparedItems);
        }

        if ($mode === 'upsert') {
            $newCount = count(array_filter(
                $preparedItems,
                fn (array $it): bool => ($it['import_action'] ?? 'create') !== 'update'
            ));

            return $currentCount + $newCount;
        }

        return $currentCount + count($preparedItems);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<array{module_id: ?int, label: string, current_count: int, projected_count: int, limit: int, excess: int}>  $warnings
     */
    private function needsCapacityConfirmation(array $payload, array $warnings): bool
    {
        return $warnings !== []
            && filter_var($payload['check_capacity'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && ! filter_var($payload['confirm_over_limit'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param  array<string, array{section_type: string, module_number: int, difficulty_level: string, items: list<array<string, mixed>>, indexes: list<int>}>  $groups
     * @return array{items_out: array<int, array<string, mixed>>, remove_count: int, capacity_warnings: list<array{module_id: ?int, label: string, current_count: int, projected_count: int, limit: int, excess: int}>}
     */
    private function prepareWholeTestBuckets(?Test $test, array $groups, string $mode, bool $collectAllErrors): array
    {
        $itemsOut = [];
        $removeCount = 0;
        $capacityWarnings = [];

        foreach ($groups as $bucket) {
            $existingModule = $test
                ? $this->findModuleInTest($test, $bucket['section_type'], $bucket['module_number'], $bucket['difficulty_level'])
                : null;
            $prepared = $this->prepareModuleItems(
                $existingModule,
                $bucket['items'],
                $mode,
                $bucket['indexes'],
                $collectAllErrors,
                $bucket['section_type']
            );
            $removeCount += $prepared['remove_count'];

            $currentCount = $existingModule ? $existingModule->questions()->count() : 0;
            $projected = $this->projectedModuleCount($currentCount, $prepared['items'], $mode);
            $warning = $existingModule
                ? $this->testManagement->moduleCapacityWarning($existingModule, $currentCount, $projected)
                : $this->testManagement->descriptorCapacityWarning(
                    $bucket['section_type'],
                    $bucket['module_number'],
                    $bucket['difficulty_level'],
                    $projected
                );
            if ($warning !== null) {
                $capacityWarnings[] = $warning;
            }

            foreach ($prepared['items'] as $localIdx => $itemResult) {
                $itemsOut[$bucket['indexes'][$localIdx]] = $itemResult;
            }
        }

        return [
            'items_out' => $itemsOut,
            'remove_count' => $removeCount,
            'capacity_warnings' => $capacityWarnings,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  list<array{module_id: ?int, label: string, current_count: int, projected_count: int, limit: int, excess: int}>  $capacityWarnings
     * @return array{create_count: int, update_count: int, remove_count: int, error_count: int, total_count: int, capacity_warnings: list<array{module_id: ?int, label: string, current_count: int, projected_count: int, limit: int, excess: int}>}
     */
    private function buildPreviewSummary(array $items, int $removeCount, array $capacityWarnings = []): array
    {
        $create = 0;
        $update = 0;
        $errors = 0;
        foreach ($items as $item) {
            if (($item['import_action'] ?? 'create') === 'update') {
                $update++;
            } else {
                $create++;
            }
            if (! empty($item['errors'])) {
                $errors++;
            }
        }

        return [
            'create_count' => $create,
            'update_count' => $update,
            'remove_count' => $removeCount,
            'error_count' => $errors,
            'total_count' => count($items),
            'capacity_warnings' => $capacityWarnings,
        ];
    }

    /**
     * @param  array<int, mixed>  $rawItems
     * @param  array<string, mixed>  $payload
     * @return array{groups: array<string, array{section_type: string, module_number: int, difficulty_level: string, items: list<array<string, mixed>>, indexes: list<int>}>, invalid_items: array<int, array<string, mixed>>}
     */
    private function groupItemsByModuleDescriptor(array $rawItems, array $payload, bool $collectErrors = false): array
    {
        $groups = [];
        $errors = [];
        $invalidItems = [];
        $allowPartial = $this->resolveMode($payload['mode'] ?? null) !== 'insert';

        foreach ($rawItems as $idx => $item) {
            if (! is_array($item)) {
                $msg = 'Question '.($idx + 1).' must be an object.';
                if ($collectErrors) {
                    $invalidItems[$idx] = [
                        'import_action' => 'create',
                        'matched_question_id' => null,
                        'errors' => [$msg],
                    ];
                } else {
                    $errors["items.{$idx}"] = [$msg];
                }
                continue;
            }
            $secType = $this->normalizeSectionType((string) ($item['section_type'] ?? ($payload['section_type'] ?? '')));
            if ($secType === null) {
                $msg = 'Question '.($idx + 1).': section_type ("reading_writing" or "math") is required for whole-test import.';
                if ($collectErrors) {
                    $normalized = $this->normalizeSingleItem($item, $allowPartial);
                    $normalized['import_action'] = 'create';
                    $normalized['matched_question_id'] = null;
                    $normalized['errors'] = [$msg];
                    $invalidItems[$idx] = $normalized;
                } else {
                    $errors["items.{$idx}.section_type"] = [$msg];
                }
                continue;
            }
            $modNum = max(1, (int) ($item['module_number'] ?? ($payload['module_number'] ?? 1)));
            $diffLevel = $this->normalizeDifficultyLevel($item['difficulty_level'] ?? ($payload['difficulty_level'] ?? Module::DIFFICULTY_STANDARD));
            $key = "{$secType}|{$modNum}|{$diffLevel}";
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'section_type' => $secType,
                    'module_number' => $modNum,
                    'difficulty_level' => $diffLevel,
                    'items' => [],
                    'indexes' => [],
                ];
            }
            $item['section_type'] = $secType;
            $item['module_number'] = $modNum;
            $item['difficulty_level'] = $diffLevel;
            $groups[$key]['items'][] = $item;
            $groups[$key]['indexes'][] = $idx;
        }

        if (! $collectErrors && $errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['groups' => $groups, 'invalid_items' => $invalidItems];
    }

    private function findModuleInTest(Test $test, string $sectionType, int $moduleNumber, string $difficultyLevel): ?Module
    {
        foreach ($test->sections as $section) {
            if ($section->type !== $sectionType) {
                continue;
            }
            foreach ($section->modules as $module) {
                if ((int) $module->module_number === $moduleNumber && $module->difficulty_level === $difficultyLevel) {
                    return $module;
                }
            }
        }

        return null;
    }

    private function findOrCreateModuleInTest(Test $test, string $sectionType, int $moduleNumber, string $difficultyLevel): Module
    {
        $existing = $this->findModuleInTest($test, $sectionType, $moduleNumber, $difficultyLevel);
        if ($existing !== null) {
            return $existing;
        }

        $section = $test->sections->firstWhere('type', $sectionType);
        if (! $section) {
            $section = Section::create([
                'test_id' => $test->id,
                'type' => $sectionType,
                'name' => $sectionType === Section::TYPE_RW ? 'Reading and Writing' : 'Math',
                'order' => $sectionType === Section::TYPE_RW ? 1 : 2,
                'created_by' => auth()->id(),
                'is_public' => false,
            ]);
            $test->sections->push($section);
        }

        $isRw = $sectionType === Section::TYPE_RW;
        $order = ($moduleNumber === 1) ? 1 : (($difficultyLevel === Module::DIFFICULTY_EASY) ? 2 : 3);
        $module = Module::create([
            'section_id' => $section->id,
            'module_number' => $moduleNumber,
            'difficulty_level' => $difficultyLevel,
            'duration_minutes' => $isRw ? Module::RW_DURATION : Module::MATH_DURATION,
            'total_questions' => $isRw ? Module::RW_QUESTIONS : Module::MATH_QUESTIONS,
            'key' => strtoupper(substr($sectionType, 0, 2)).'_M'.$moduleNumber.'_'.strtoupper($difficultyLevel).'_'.strtoupper(Str::random(6)),
            'order' => $order,
            'created_by' => auth()->id(),
            'is_public' => false,
        ]);
        $module->sections()->syncWithoutDetaching([$section->id]);
        $module->setRelation('section', $section);
        $section->setRelation('modules', $section->modules->push($module));

        return $module;
    }

    /**
     * Match, merge, and validate items for one target module (or preview module placeholder).
     *
     * @param  array<int, mixed>  $rawItems
     * @param  list<int>  $globalIndexes
     * @return array{items: list<array<string, mixed>>, remove_count: int}
     */
    private function prepareModuleItems(
        ?Module $module,
        array $rawItems,
        string $mode,
        array $globalIndexes,
        bool $collectAllErrors,
        ?string $fallbackSectionType = null
    ): array {
        $sectionType = $module !== null
            ? ($this->testManagement->resolveModuleSection($module)->type ?? $fallbackSectionType)
            : $fallbackSectionType;
        $isPatchMode = $mode !== 'insert';

        $byId = [];
        $byExternalId = [];
        $byPosition = [];
        $totalExisting = 0;

        if ($module !== null && $isPatchMode) {
            $existingQuestions = $module->questions()
                ->with(['passage', 'answerChoices', 'sprCorrectAnswers', 'explanation'])
                ->orderBy('module_questions.position')
                ->get();
            $totalExisting = $existingQuestions->count();
            foreach ($existingQuestions as $eq) {
                $byId[(int) $eq->id] = $eq;
                $ext = trim((string) ($eq->external_id ?? ''));
                if ($ext !== '' && ! isset($byExternalId[$ext])) {
                    $byExternalId[$ext] = $eq;
                }
                $pos = (int) ($eq->pivot->position ?? 0);
                if ($pos > 0 && ! isset($byPosition[$pos])) {
                    $byPosition[$pos] = $eq;
                }
            }
        }

        $seenMatchedIds = [];
        $usedPassageIds = [];
        $seenSignatures = [];
        $allErrors = [];
        $preparedItems = [];

        foreach ($rawItems as $localIndex => $rawItem) {
            $globalIndex = $globalIndexes[$localIndex] ?? $localIndex;
            $path = 'items.'.$globalIndex;
            $label = 'Question '.($globalIndex + 1);
            $rowErrors = [];

            $normalizedRaw = $this->normalizeSingleItem(is_array($rawItem) ? $rawItem : [], $isPatchMode);
            $providedFields = array_keys($normalizedRaw);

            $matched = null;
            if ($module !== null && $isPatchMode) {
                $rawQid = isset($normalizedRaw['question_id']) && is_numeric($normalizedRaw['question_id'])
                    ? (int) $normalizedRaw['question_id']
                    : null;
                $rawExt = trim((string) ($normalizedRaw['external_id'] ?? ''));
                $rawPosVal = $normalizedRaw['question_number'] ?? ($normalizedRaw['position'] ?? null);
                $rawPos = (is_numeric($rawPosVal) && (int) $rawPosVal > 0) ? (int) $rawPosVal : null;

                if ($rawQid !== null && $rawQid > 0) {
                    if (isset($byId[$rawQid])) {
                        $matched = $byId[$rawQid];
                    } else {
                        $msg = "{$label}: question #{$rawQid} does not belong to target module \"{$module->key}\".";
                        $allErrors[$path.'.question_id'][] = $msg;
                        $rowErrors[] = $msg;
                    }
                } elseif ($rawExt !== '' && isset($byExternalId[$rawExt])) {
                    $matched = $byExternalId[$rawExt];
                } elseif ($rawPos !== null && isset($byPosition[$rawPos])) {
                    $matched = $byPosition[$rawPos];
                }

                if ($matched !== null) {
                    if (isset($seenMatchedIds[$matched->id])) {
                        $msg = "{$label}: question #{$matched->id} is matched by multiple rows in this import.";
                        $allErrors[$path.'.question_id'][] = $msg;
                        $rowErrors[] = $msg;
                        $matched = null;
                    } else {
                        $seenMatchedIds[$matched->id] = true;
                    }
                }
            }

            if ($matched !== null) {
                $base = $this->questionToImportArray($matched);
                $merged = $base;
                foreach ($normalizedRaw as $k => $v) {
                    if ($k === 'passage' && is_array($v)) {
                        $merged['passage'] = array_merge((array) ($base['passage'] ?? []), $v);
                    } elseif ($v !== null || in_array($k, ['skill_subdomain', 'external_id', 'expected_time', 'spr_hint', 'explanation', 'rationale_a', 'rationale_b', 'rationale_c', 'rationale_d', 'strategy_tip', 'common_mistakes'], true)) {
                        $merged[$k] = $v;
                    }
                }
                $effectiveType = $merged['question_type'] ?? Question::TYPE_MCQ;
                if ($effectiveType === Question::TYPE_MCQ && empty($normalizedRaw['choices']) && (! empty($normalizedRaw['correct_choice']) || ! empty($normalizedRaw['correct_answer']))) {
                    $ans = strtoupper(trim((string) ($normalizedRaw['correct_choice'] ?? $normalizedRaw['correct_answer'])));
                    $merged['correct_choice'] = $ans;
                    if (! empty($merged['choices']) && is_array($merged['choices'])) {
                        foreach ($merged['choices'] as $ci => $ch) {
                            $merged['choices'][$ci]['is_correct'] = (strtoupper(trim((string) ($ch['label'] ?? ''))) === $ans);
                        }
                    }
                }
                if ($effectiveType === Question::TYPE_SPR && ! isset($normalizedRaw['spr_correct_answers']) && isset($normalizedRaw['correct_answer'])) {
                    $ans = $normalizedRaw['correct_answer'];
                    $merged['spr_correct_answers'] = is_array($ans) ? $ans : [$ans];
                    $providedFields[] = 'spr_correct_answers';
                }
                $item = $merged;
            } else {
                $item = $this->normalizeSingleItem(is_array($rawItem) ? $rawItem : [], false);
            }

            // Preserve any ZIP media errors computed prior to row validation
            if (! empty($rawItem['errors']) && is_array($rawItem['errors'])) {
                foreach ($rawItem['errors'] as $preErr) {
                    if (is_string($preErr) && $preErr !== '') {
                        $rowErrors[] = $preErr;
                    }
                }
            }

            // Run schema field rules against this single item cleanly while keeping global item key
            $singleValidator = Validator::make(
                ['items' => [$globalIndex => $item]],
                $this->singleItemRulesForIndex($globalIndex),
                $this->bulkItemValidationMessages(),
                $this->bulkItemAttributeNames(['items' => [$globalIndex => $item]])
            );

            if ($singleValidator->fails()) {
                foreach ($singleValidator->errors()->messages() as $errKey => $messages) {
                    foreach ($messages as $m) {
                        $allErrors[$errKey][] = $m;
                        $rowErrors[] = $m;
                    }
                }
            } else {
                $validatedItem = $singleValidator->validated()['items'][$globalIndex];
                // Preserve extra keys parsed cleanly (like correct_choice, import metadata, irt)
                $item = array_merge($item, $validatedItem);
            }

            if (! empty($item['section_type']) && $sectionType !== null && $item['section_type'] !== $sectionType) {
                $msg = "{$label} section type ({$item['section_type']}) does not match module section type ({$sectionType}).";
                $allErrors[$path.'.section_type'][] = $msg;
                $rowErrors[] = $msg;
            }

            if (($item['question_type'] ?? null) === Question::TYPE_SPR && $sectionType !== null && $sectionType !== Section::TYPE_MATH) {
                $msg = $sectionType === Section::TYPE_RW
                    ? "{$label} is a student-produced response, but Reading & Writing modules only allow multiple choice."
                    : "{$label} is a student-produced response, which is only allowed in Math modules.";
                $allErrors[$path.'.question_type'][] = $msg;
                $rowErrors[] = $msg;
            }

            if ($sectionType !== null) {
                $item['section_type'] = $sectionType;
            }

            if ($sectionType === Section::TYPE_RW) {
                $pId = $item['passage_id'] ?? null;
                if ($pId) {
                    if (in_array($pId, $usedPassageIds, true)) {
                        $msg = "{$label} reuses passage #{$pId}, which another question in this import already claims. Reading & Writing needs one passage per question.";
                        $allErrors[$path.'.passage_id'][] = $msg;
                        $rowErrors[] = $msg;
                    }
                    $usedPassageIds[] = $pId;

                    $ownedElsewhere = Question::where('passage_id', $pId)
                        ->when($matched !== null, fn ($q) => $q->where('id', '!=', $matched->id))
                        ->exists();
                    if ($ownedElsewhere) {
                        $msg = "{$label} points at passage #{$pId}, which is already linked to an existing question. Reading & Writing needs one passage per question.";
                        $allErrors[$path.'.passage_id'][] = $msg;
                        $rowErrors[] = $msg;
                    }
                } elseif ($matched === null) {
                    $inlineContent = is_array($item['passage'] ?? null)
                        ? trim((string) ($item['passage']['content'] ?? ''))
                        : (is_string($item['passage'] ?? null) ? trim((string) $item['passage']) : '');
                    if ($inlineContent === '') {
                        $msg = "{$label} has no passage. Every Reading & Writing question needs passage text (or a passage_id).";
                        $allErrors[$path.'.passage'][] = $msg;
                        $rowErrors[] = $msg;
                    }
                }
            }

            $item['is_complete'] = true;
            if (empty($item['difficulty'])) {
                $item['difficulty'] = 'medium';
                $item['is_complete'] = false;
            }
            if (empty($item['skill_domain'])) {
                $item['skill_domain'] = $sectionType === Section::TYPE_MATH ? 'algebra' : 'information_and_ideas';
                $item['is_complete'] = false;
            }
            if ($sectionType === Section::TYPE_RW && isset($item['passage']) && is_array($item['passage']) && empty($item['passage']['genre'])) {
                $item['passage']['genre'] = 'humanities';
            }

            foreach ([
                fn () => $this->assertTaxonomyIsKnown($item, $path, $label, $sectionType),
                fn () => $this->assertAnswerKeyIsUsable($item, $path, $label),
                fn () => $this->assertContentIsImportable($item, $path, $label),
            ] as $check) {
                try {
                    $check();
                } catch (ValidationException $ve) {
                    foreach ($ve->errors() as $ek => $msgs) {
                        foreach ($msgs as $m) {
                            $allErrors[$ek][] = $m;
                            $rowErrors[] = $m;
                        }
                    }
                }
            }

            $passageContent = '';
            if (isset($item['passage']) && is_array($item['passage'])) {
                $passageContent = (string) ($item['passage']['content'] ?? $item['passage']['text'] ?? '');
            } elseif (isset($item['passage']) && is_string($item['passage'])) {
                $passageContent = $item['passage'];
            }
            $choicesJson = isset($item['choices']) ? json_encode($item['choices']) : '';
            $itemSignature = md5(implode('|', [
                preg_replace('/\s+/', ' ', trim((string) ($item['stem'] ?? ''))),
                preg_replace('/\s+/', ' ', trim($passageContent)),
                (string) $choicesJson,
            ]));

            if (trim((string) ($item['stem'] ?? '')) !== '' && isset($seenSignatures[$itemSignature])) {
                $msg = "{$label} is an exact duplicate of question ".($seenSignatures[$itemSignature] + 1).' in this import.';
                $allErrors[$path.'.stem'][] = $msg;
                $rowErrors[] = $msg;
            }
            $seenSignatures[$itemSignature] = $globalIndex;

            $item['explanation'] = $item['explanation'] ?? null;
            $item['rationale_a'] = $item['rationale_a'] ?? null;
            $item['rationale_b'] = $item['rationale_b'] ?? null;
            $item['rationale_c'] = $item['rationale_c'] ?? null;
            $item['rationale_d'] = $item['rationale_d'] ?? null;
            $item['strategy_tip'] = $item['strategy_tip'] ?? null;
            $item['common_mistakes'] = $item['common_mistakes'] ?? null;
            $item['matched_question_id'] = $matched?->id;
            $item['import_action'] = $matched !== null ? 'update' : 'create';
            $item['_provided_fields'] = array_values(array_unique($providedFields));

            if ($collectAllErrors) {
                $item['errors'] = array_values(array_unique($rowErrors));
            }

            $preparedItems[] = $item;
        }

        if (! $collectAllErrors && $allErrors !== []) {
            throw ValidationException::withMessages($allErrors);
        }

        $removeCount = ($mode === 'replace' && $module !== null)
            ? max(0, $totalExisting - count($seenMatchedIds))
            : 0;

        return [
            'items' => $preparedItems,
            'remove_count' => $removeCount,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function persistModuleItems(Module $module, array $items, string $mode, int $startPos): array
    {
        $sectionType = $this->testManagement->resolveModuleSection($module)?->type;
        $createdIds = [];
        $updatedIds = [];
        $removedIds = [];
        $touchedIds = [];
        $orderedQuestionIds = [];
        $passagesCreated = 0;

        if ($mode === 'insert') {
            $this->testManagement->shiftModulePositions($module->id, $startPos, count($items));
        }

        $existingMaxPos = (int) DB::table('module_questions')->where('module_id', $module->id)->max('position');
        $nextAppendPos = $existingMaxPos + 1;
        $tempReplacePos = $existingMaxPos + 1000;
        $insertPos = $startPos;

        foreach ($items as $index => $item) {
            if (($item['import_action'] ?? 'create') === 'update' && ! empty($item['matched_question_id'])) {
                $existing = Question::with(['passage', 'answerChoices', 'sprCorrectAnswers', 'explanation'])
                    ->findOrFail((int) $item['matched_question_id']);

                $provided = array_flip((array) ($item['_provided_fields'] ?? []));
                $hasContentMutation = array_intersect_key($provided, array_flip([
                    'stem', 'question_type', 'difficulty', 'skill_domain', 'skill_subdomain',
                    'spr_hint', 'paired_passage_id', 'irt_a', 'irt_b', 'irt_c',
                    'irt_calibration_status', 'is_pretest', 'calculator_allowed', 'expected_time',
                    'passage', 'passage_id', 'choices', 'correct_choice', 'correct_answer',
                    'spr_correct_answers', 'explanation', 'rationale_a', 'rationale_b',
                    'rationale_c', 'rationale_d', 'strategy_tip', 'common_mistakes',
                ])) !== [] || (isset($provided['external_id']) && ($item['external_id'] ?? null) !== $existing->external_id);

                $user = auth()->user();
                $isForeign = $user !== null && $user->role !== 'admin' && (int) $existing->created_by !== (int) $user->id;
                $isShared = DB::table('module_questions')
                    ->where('question_id', $existing->id)
                    ->where('module_id', '!=', $module->id)
                    ->exists();
                if ($hasContentMutation && ($existing->is_snapshot || $isForeign || $isShared)) {
                    $copyId = $this->testManagement->createEditableQuestionCopy($existing, $user?->id);
                    DB::table('module_questions')
                        ->where('module_id', $module->id)
                        ->where('question_id', $existing->id)
                        ->update(['question_id' => $copyId]);
                    $existing = Question::with(['passage', 'answerChoices', 'sprCorrectAnswers', 'explanation'])
                        ->findOrFail($copyId);
                }

                $updateAttrs = [];
                foreach ([
                    'stem', 'question_type', 'difficulty', 'skill_domain', 'skill_subdomain',
                    'spr_hint', 'external_id', 'paired_passage_id', 'irt_a', 'irt_b', 'irt_c',
                ] as $col) {
                    if (isset($provided[$col]) && array_key_exists($col, $item)) {
                        $updateAttrs[$col] = $item[$col];
                    }
                }
                if (isset($provided['irt_calibration_status']) && in_array($item['irt_calibration_status'] ?? null, ['provisional', 'calibrated'], true)) {
                    $updateAttrs['irt_calibration_status'] = $item['irt_calibration_status'];
                }
                if (isset($provided['is_pretest'])) {
                    $updateAttrs['is_pretest'] = (bool) $item['is_pretest'];
                }
                if (isset($provided['calculator_allowed'])) {
                    $updateAttrs['calculator_allowed'] = (bool) $item['calculator_allowed'];
                }
                if (isset($provided['expected_time'])) {
                    $updateAttrs['expected_time'] = is_numeric($item['expected_time']) ? (int) $item['expected_time'] : null;
                }
                if (isset($provided['difficulty']) || isset($provided['skill_domain'])) {
                    $effDiff = $updateAttrs['difficulty'] ?? $existing->difficulty;
                    $effDom = $updateAttrs['skill_domain'] ?? $existing->skill_domain;
                    $updateAttrs['is_complete'] = ! empty($effDiff) && ! empty($effDom);
                }
                Question::syncProvisionalIrt($updateAttrs, $existing);

                if (isset($provided['passage']) && $sectionType === Section::TYPE_RW && is_array($item['passage'] ?? null) && trim((string) ($item['passage']['content'] ?? '')) !== '') {
                    $sharedPassage = $existing->passage_id
                        && Question::where('passage_id', $existing->passage_id)->where('id', '!=', $existing->id)->exists();
                    if ($existing->passage_id && $existing->passage && ! $sharedPassage) {
                        $pAttrs = ['content' => $item['passage']['content']];
                        foreach (['passage_type', 'genre', 'word_count', 'source_title', 'source_author', 'source_year'] as $pk) {
                            if (isset($item['passage'][$pk])) {
                                $pAttrs[$pk] = $item['passage'][$pk];
                            }
                        }
                        $existing->passage->update($pAttrs);
                    } else {
                        $passage = $this->createPassageFromBulkArray($item['passage']);
                        $updateAttrs['passage_id'] = $passage->id;
                        $passagesCreated++;
                    }
                } elseif (isset($provided['passage_id']) && ! empty($item['passage_id'])) {
                    $updateAttrs['passage_id'] = (int) $item['passage_id'];
                }

                if ($updateAttrs !== []) {
                    $existing->update($updateAttrs);
                }

                $effType = $updateAttrs['question_type'] ?? $existing->question_type;
                if ($effType === Question::TYPE_MCQ) {
                    DB::table('spr_correct_answers')->where('question_id', $existing->id)->delete();
                    if (isset($provided['choices']) && is_array($item['choices'] ?? null)) {
                        foreach ($item['choices'] as $ord => $choiceData) {
                            AnswerChoice::updateOrCreate(
                                ['question_id' => $existing->id, 'label' => $choiceData['label']],
                                [
                                    'content' => $choiceData['content'],
                                    'is_correct' => (bool) ($choiceData['is_correct'] ?? false),
                                    'order' => (int) ($choiceData['order'] ?? ($ord + 1)),
                                ]
                            );
                        }
                    } elseif (isset($provided['correct_choice']) || isset($provided['correct_answer'])) {
                        $ans = strtoupper(trim((string) ($item['correct_choice'] ?? '')));
                        foreach ($existing->answerChoices as $choice) {
                            $choice->update(['is_correct' => strtoupper($choice->label) === $ans]);
                        }
                    }
                } else {
                    if (isset($provided['spr_correct_answers']) && is_array($item['spr_correct_answers'] ?? null)) {
                        $existing->answerChoices()->delete();
                        DB::table('spr_correct_answers')->where('question_id', $existing->id)->delete();
                        foreach ($item['spr_correct_answers'] as $answerText) {
                            DB::table('spr_correct_answers')->insert([
                                'question_id' => $existing->id,
                                'answer' => $answerText,
                                'answer_type' => 'exact',
                                'created_at' => now(),
                            ]);
                        }
                    }
                }

                $expFields = [];
                foreach (['explanation', 'rationale_a', 'rationale_b', 'rationale_c', 'rationale_d', 'strategy_tip', 'common_mistakes'] as $ef) {
                    if (isset($provided[$ef]) && array_key_exists($ef, $item)) {
                        $expFields[$ef] = $item[$ef];
                    }
                }
                if ($expFields !== []) {
                    if (array_key_exists('explanation', $expFields) && $expFields['explanation'] === null) {
                        $expFields['explanation'] = '';
                    }
                    if ($existing->explanation) {
                        $existing->explanation->update($expFields);
                    } else {
                        $expFields['explanation'] ??= '';
                        $existing->explanation()->create($expFields);
                    }
                }

                $updatedIds[] = $existing->id;
                $touchedIds[] = $existing->id;
                $orderedQuestionIds[] = $existing->id;
                continue;
            }

            $passageId = $item['passage_id'] ?? null;
            $inline = $item['passage'] ?? null;
            if (is_array($inline) && trim((string) ($inline['content'] ?? '')) !== '') {
                $passage = $this->createPassageFromBulkArray($inline);
                $passageId = $passage->id;
                $passagesCreated++;
            }

            if ($sectionType === Section::TYPE_RW && empty($passageId)) {
                throw ValidationException::withMessages([
                    "items.$index.passage" => ['Question '.($index + 1).' has no passage. Every Reading & Writing question needs passage text (or a passage_id).'],
                ]);
            }

            $questionAttrs = [
                'passage_id' => $passageId,
                'paired_passage_id' => $item['paired_passage_id'] ?? null,
                'stem' => $item['stem'],
                'question_type' => $item['question_type'],
                'difficulty' => $item['difficulty'],
                'is_pretest' => (bool) ($item['is_pretest'] ?? false),
                'is_complete' => (bool) ($item['is_complete'] ?? true),
                'section_type' => $sectionType,
                'skill_domain' => $item['skill_domain'],
                'skill_subdomain' => $item['skill_subdomain'] ?? null,
                'expected_time' => isset($item['expected_time']) && is_numeric($item['expected_time']) ? (int) $item['expected_time'] : null,
                'spr_hint' => $item['spr_hint'] ?? null,
                'calculator_allowed' => (bool) ($item['calculator_allowed'] ?? true),
                'external_id' => $item['external_id'] ?? null,
                'created_by' => auth()->id(),
            ];
            foreach (['irt_a', 'irt_b', 'irt_c'] as $param) {
                if (isset($item[$param]) && is_numeric($item[$param])) {
                    $questionAttrs[$param] = (float) $item[$param];
                }
            }
            if (in_array($item['irt_calibration_status'] ?? null, ['provisional', 'calibrated'], true)) {
                $questionAttrs['irt_calibration_status'] = $item['irt_calibration_status'];
            }
            Question::syncProvisionalIrt($questionAttrs, null);

            $question = Question::create($questionAttrs);
            $attachPos = match ($mode) {
                'replace' => $tempReplacePos++,
                'upsert' => $nextAppendPos++,
                default => $insertPos++,
            };
            $module->questions()->attach($question->id, ['position' => $attachPos]);

            if ($item['question_type'] === Question::TYPE_MCQ) {
                foreach ($item['choices'] as $ord => $choiceData) {
                    AnswerChoice::create([
                        'question_id' => $question->id,
                        'label' => $choiceData['label'],
                        'content' => $choiceData['content'],
                        'is_correct' => (bool) ($choiceData['is_correct'] ?? false),
                        'order' => (int) ($choiceData['order'] ?? ($ord + 1)),
                    ]);
                }
            } else {
                foreach ($item['spr_correct_answers'] as $answerText) {
                    DB::table('spr_correct_answers')->insert([
                        'question_id' => $question->id,
                        'answer' => $answerText,
                        'answer_type' => 'exact',
                        'created_at' => now(),
                    ]);
                }
            }

            if (! empty($item['explanation']) || ! empty($item['strategy_tip']) || ! empty($item['common_mistakes'])
                || ! empty($item['rationale_a']) || ! empty($item['rationale_b']) || ! empty($item['rationale_c']) || ! empty($item['rationale_d'])) {
                QuestionExplanation::create([
                    'question_id' => $question->id,
                    'explanation' => $item['explanation'] ?? '',
                    'rationale_a' => $item['rationale_a'] ?? null,
                    'rationale_b' => $item['rationale_b'] ?? null,
                    'rationale_c' => $item['rationale_c'] ?? null,
                    'rationale_d' => $item['rationale_d'] ?? null,
                    'strategy_tip' => $item['strategy_tip'] ?? null,
                    'common_mistakes' => $item['common_mistakes'] ?? null,
                ]);
            }

            $createdIds[] = $question->id;
            $touchedIds[] = $question->id;
            $orderedQuestionIds[] = $question->id;
        }

        if ($mode === 'replace') {
            $existingIds = DB::table('module_questions')->where('module_id', $module->id)->pluck('question_id')->map(fn ($id) => (int) $id)->all();
            $omittedIds = array_values(array_diff($existingIds, $orderedQuestionIds));

            if ($omittedIds !== []) {
                DB::table('module_questions')
                    ->where('module_id', $module->id)
                    ->whereIn('question_id', $omittedIds)
                    ->delete();

                $user = auth()->user();
                foreach ($omittedIds as $omittedId) {
                    $stillUsed = DB::table('module_questions')->where('question_id', $omittedId)->exists()
                        || DB::table('user_test_answers')->where('question_id', $omittedId)->exists();
                    if (! $stillUsed) {
                        $orphan = Question::whereKey($omittedId)->where('is_snapshot', false)->first();
                        $canDeleteOrphan = $orphan !== null
                            && ($user === null || $user->role === 'admin' || (int) $orphan->created_by === (int) $user->id);
                        if ($canDeleteOrphan) {
                            $orphan->delete();
                            $removedIds[] = $omittedId;
                        }
                    }
                }
            }

            $this->testManagement->resequenceModuleQuestions($module->id, $orderedQuestionIds);
        }

        return [
            'module_id' => $module->id,
            'question_ids' => $touchedIds,
            'created_ids' => $createdIds,
            'updated_ids' => $updatedIds,
            'removed_ids' => $removedIds,
            'passages_created' => $passagesCreated,
        ];
    }

    /**
     * Canonical array shape shared by partial-patch merging and round-trip exports.
     *
     * @param  array{module_number?: int, difficulty_level?: string, position?: int}|null  $moduleMeta
     * @return array<string, mixed>
     */
    public function questionToImportArray(Question $question, ?array $moduleMeta = null): array
    {
        $question->loadMissing(['passage', 'answerChoices', 'sprCorrectAnswers', 'explanation']);

        $item = [
            'question_id' => $question->id,
            'external_id' => $question->external_id,
            'section_type' => $question->section_type,
        ];

        if ($moduleMeta !== null) {
            if (isset($moduleMeta['module_number'])) {
                $item['module_number'] = (int) $moduleMeta['module_number'];
            }
            if (isset($moduleMeta['difficulty_level'])) {
                $item['difficulty_level'] = (string) $moduleMeta['difficulty_level'];
            }
            if (isset($moduleMeta['position'])) {
                $item['question_number'] = (int) $moduleMeta['position'];
                $item['position'] = (int) $moduleMeta['position'];
            }
        }

        $item += [
            'question_type' => $question->question_type,
            'difficulty' => $question->difficulty,
            'skill_domain' => $question->skill_domain,
            'skill_subdomain' => $question->skill_subdomain,
            'is_pretest' => (bool) $question->is_pretest,
            'calculator_allowed' => (bool) $question->calculator_allowed,
            'expected_time' => $question->expected_time,
            'irt_a' => $question->irt_a,
            'irt_b' => $question->irt_b,
            'irt_c' => $question->irt_c,
            'irt_calibration_status' => $question->irt_calibration_status,
            'stem' => $question->stem,
        ];

        if ($question->passage) {
            $item['passage_id'] = $question->passage_id;
            $item['passage'] = array_filter([
                'content' => $question->passage->content,
                'passage_type' => $question->passage->passage_type,
                'genre' => $question->passage->genre,
                'word_count' => $question->passage->word_count,
                'source_title' => $question->passage->source_title,
                'source_author' => $question->passage->source_author,
                'source_year' => $question->passage->source_year,
            ], fn ($v) => $v !== null);
        }

        if ($question->question_type === Question::TYPE_MCQ) {
            $choices = $question->answerChoices->sortBy('order')->values();
            $item['choices'] = $choices->map(fn (AnswerChoice $c): array => [
                'label' => $c->label,
                'content' => $c->content,
                'is_correct' => (bool) $c->is_correct,
                'order' => (int) $c->order,
            ])->all();
            $correct = $choices->firstWhere('is_correct', true);
            if ($correct) {
                $item['correct_choice'] = $correct->label;
            }
        } else {
            $item['spr_correct_answers'] = $question->sprCorrectAnswers->pluck('answer')->values()->all();
            if ($question->spr_hint !== null) {
                $item['spr_hint'] = $question->spr_hint;
            }
        }

        if ($question->explanation) {
            $exp = $question->explanation;
            $item['explanation'] = $exp->explanation;
            foreach (['rationale_a', 'rationale_b', 'rationale_c', 'rationale_d', 'strategy_tip', 'common_mistakes'] as $f) {
                if ($exp->$f !== null) {
                    $item[$f] = $exp->$f;
                }
            }
        }

        return $item;
    }

    /**
     * skill_domain and skill_subdomain are plain strings in the database and
     * are used directly as grouping keys by the score report and the analytics
     * summaries. An invented value never fails at import time — it just becomes
     * a one-question "skill" and quietly ruins weak-area reporting, so reject
     * it here where a human is still looking at the preview.
     *
     * @param  array<string, mixed>  $item
     */
    private function assertTaxonomyIsKnown(array $item, string $path, string $label, ?string $sectionType): void
    {
        $domain = (string) ($item['skill_domain'] ?? '');
        if ($domain === '') {
            return;
        }

        if (! SatTaxonomy::isValidDomain($domain, $sectionType)) {
            throw ValidationException::withMessages([
                $path.'.skill_domain' => [
                    "{$label}: unknown skill_domain \"{$domain}\". Allowed: ".implode(', ', SatTaxonomy::domains($sectionType)).'.',
                ],
            ]);
        }

        $subdomain = trim((string) ($item['skill_subdomain'] ?? ''));
        if ($subdomain === '' || SatTaxonomy::isValidSubdomain($domain, $subdomain)) {
            return;
        }

        $belongsTo = SatTaxonomy::domainForSubdomain($subdomain);
        $message = $belongsTo !== null
            ? "{$label}: skill_subdomain \"{$subdomain}\" belongs to domain \"{$belongsTo}\", not \"{$domain}\"."
            : "{$label}: unknown skill_subdomain \"{$subdomain}\".";

        throw ValidationException::withMessages([
            $path.'.skill_subdomain' => [
                $message.' Allowed for '.$domain.': '.implode(', ', SatTaxonomy::subdomains($domain)).'.',
            ],
        ]);
    }

    /**
     * A question with no correct answer imports cleanly today and marks every
     * student wrong forever. Catch it before it reaches the database.
     *
     * @param  array<string, mixed>  $item
     */
    private function assertAnswerKeyIsUsable(array $item, string $path, string $label): void
    {
        if (($item['question_type'] ?? null) === 'multiple_choice') {
            $choices = $item['choices'] ?? null;

            if (! is_array($choices) || count($choices) !== 4) {
                throw ValidationException::withMessages([
                    $path.'.choices' => ["{$label} requires exactly 4 answer choices (A, B, C, D)."],
                ]);
            }

            $inspection = TestStructureService::inspectMcqChoices($choices);
            if ($inspection['has_empty_content']) {
                throw ValidationException::withMessages([
                    $path.'.choices' => ["{$label} has empty answer choice content."],
                ]);
            }
            if (! $inspection['is_valid_abcd']) {
                throw ValidationException::withMessages([
                    $path.'.choices' => ["{$label} must have four distinct answer choices labeled A, B, C, and D."],
                ]);
            }

            $correctCount = count($inspection['correct_labels']);
            if ($correctCount !== 1) {
                throw ValidationException::withMessages([
                    $path.'.correct_choice' => [
                        $correctCount === 0
                            ? "{$label}: no answer choice is marked correct — check that correct_choice matches one of: A, B, C, D."
                            : "{$label}: exactly one answer choice may be marked correct, found {$correctCount}.",
                    ],
                ]);
            }

            return;
        }

        $answers = array_filter(
            (array) ($item['spr_correct_answers'] ?? []),
            fn ($answer) => trim((string) $answer) !== ''
        );

        if ($answers === []) {
            throw ValidationException::withMessages([
                $path.'.spr_correct_answers' => ["{$label} is a student-produced response but has no accepted answer. Add spr_correct_answers, for example [\"3\", \"3.0\"]."],
            ]);
        }
    }

    /**
     * Two failure modes that otherwise reach students as garbled formulas.
     *
     * Control characters mean the source JSON spelled LaTeX with a single
     * backslash: `\frac` is a valid JSON escape for form feed, `\text` for tab,
     * `\neq` for newline. Those parse without error and silently corrupt the
     * formula, unlike `\pi` or `\%` which fail loudly at decode time.
     *
     * An odd number of `$$` means a delimiter was dropped, so the rest of the
     * field renders as raw LaTeX source.
     *
     * @param  array<string, mixed>  $item
     */
    private function assertContentIsImportable(array $item, string $path, string $label): void
    {
        foreach ($this->contentFields($item) as $field => $value) {
            $where = "{$label} {$this->fieldLabel($field)}";

            if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) {
                throw ValidationException::withMessages([
                    $path.'.'.$field => [
                        "{$where} contains control characters, which means LaTeX backslashes were not escaped for JSON. Write \"\\\\frac\" and \"\\\\text\" in the JSON file, not \"\\frac\" and \"\\text\".",
                    ],
                ]);
            }

            if (QuestionContentRenderer::hasTabInsideMath($value)) {
                throw ValidationException::withMessages([
                    $path.'.'.$field => [
                        "{$where} contains a tab inside a math formula, which usually means \"\\text\" was written with a single backslash in the JSON file.",
                    ],
                ]);
            }

            $outsideCode = preg_replace('/'.QuestionContentRenderer::MARKDOWN_CODE_PATTERN.'/is', '', $value) ?? $value;
            $displayDelimiterCount = preg_match_all('/(?<!\\\\)(?:\\\\\\\\)*\$\$/', $outsideCode);
            if ($displayDelimiterCount % 2 !== 0) {
                throw ValidationException::withMessages([
                    $path.'.'.$field => [
                        "{$where} has unbalanced \$\$ delimiters — {$displayDelimiterCount} found, and every display formula must open and close with \$\$.",
                    ],
                ]);
            }
        }
    }

    /**
     * Human label for an item field, including `choices.A` style keys.
     */
    private function fieldLabel(string $field): string
    {
        if (str_starts_with($field, 'choices.')) {
            return 'choice '.substr($field, strlen('choices.'));
        }

        return self::ITEM_FIELD_LABELS[$field] ?? $field;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, string>
     */
    private function contentFields(array $item): array
    {
        $fields = [];

        foreach (['stem', 'explanation', 'rationale_a', 'rationale_b', 'rationale_c', 'rationale_d', 'strategy_tip', 'common_mistakes', 'spr_hint'] as $key) {
            if (is_string($item[$key] ?? null) && $item[$key] !== '') {
                $fields[$key] = $item[$key];
            }
        }

        $passage = $item['passage'] ?? null;
        if (is_array($passage) && is_string($passage['content'] ?? null)) {
            $fields['passage'] = $passage['content'];
        } elseif (is_string($passage) && $passage !== '') {
            $fields['passage'] = $passage;
        }

        foreach ((array) ($item['choices'] ?? []) as $ord => $choice) {
            $content = is_array($choice) ? ($choice['content'] ?? null) : $choice;
            if (is_string($content) && $content !== '') {
                $label = is_array($choice) ? ($choice['label'] ?? $ord) : $ord;
                $fields['choices.'.$label] = $content;
            }
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function normalizeSingleItem(array $row, bool $isPatchMode = false): array
    {
        if (! isset($row['skill_domain']) && isset($row['domain'])) {
            $row['skill_domain'] = $row['domain'];
            unset($row['domain']);
        }
        if (! isset($row['expected_time']) && isset($row['time_expected'])) {
            $row['expected_time'] = $row['time_expected'];
            unset($row['time_expected']);
        }
        if (isset($row['section_type']) && is_string($row['section_type'])) {
            $normSec = $this->normalizeSectionType($row['section_type']);
            if ($normSec !== null) {
                $row['section_type'] = $normSec;
            }
        }

        if (! isset($row['question_type'])) {
            if (isset($row['type'])) {
                $row['question_type'] = $row['type'];
                unset($row['type']);
            } elseif (! $isPatchMode) {
                $row['question_type'] = (! isset($row['choices']) || $row['choices'] === '')
                    ? Question::TYPE_SPR
                    : Question::TYPE_MCQ;
            }
        }

        if (isset($row['passage']) && is_string($row['passage']) && trim($row['passage']) !== '') {
            $row['passage'] = ['content' => $row['passage']];
        }

        $correctAns = $row['correct_answer'] ?? ($row['correct_choice'] ?? null);
        if (is_string($correctAns) && trim($correctAns) !== '' && ! isset($row['correct_choice'])) {
            $trimmedAns = strtoupper(trim($correctAns));
            if (in_array($trimmedAns, ['A', 'B', 'C', 'D'], true) && (($row['question_type'] ?? null) !== Question::TYPE_SPR)) {
                $row['correct_choice'] = $trimmedAns;
            }
        } elseif (isset($row['correct_choice']) && is_string($row['correct_choice'])) {
            $row['correct_choice'] = strtoupper(trim($row['correct_choice']));
        }

        $qType = $row['question_type'] ?? (isset($row['choices']) ? Question::TYPE_MCQ : null);
        if ($qType === Question::TYPE_MCQ && isset($row['choices']) && is_array($row['choices'])) {
            if (! array_is_list($row['choices'])) {
                $normalizedChoices = [];
                foreach ($row['choices'] as $label => $content) {
                    $normalizedChoices[] = [
                        'label' => $label,
                        'content' => $content,
                        'is_correct' => (strtoupper(trim((string) $label)) === strtoupper(trim((string) $correctAns))),
                    ];
                }
                $row['choices'] = $normalizedChoices;
            } elseif (isset($row['choices'][0]) && is_string($row['choices'][0])) {
                $normalizedChoices = [];
                $labels = ['A', 'B', 'C', 'D'];
                foreach ($row['choices'] as $idx => $content) {
                    $label = $labels[$idx] ?? chr(65 + $idx);
                    $normalizedChoices[] = [
                        'label' => $label,
                        'content' => $content,
                        'is_correct' => (strtoupper(trim((string) $label)) === strtoupper(trim((string) $correctAns))),
                    ];
                }
                $row['choices'] = $normalizedChoices;
            } elseif (isset($row['choices'][0]) && is_array($row['choices'][0]) && $correctAns !== null) {
                foreach ($row['choices'] as $idx => $choice) {
                    if (! isset($choice['is_correct'])) {
                        $row['choices'][$idx]['is_correct'] = (
                            strtoupper(trim((string) ($choice['label'] ?? ''))) === strtoupper(trim((string) $correctAns))
                        );
                    }
                }
            }
        } elseif ($qType === Question::TYPE_SPR && ! isset($row['spr_correct_answers']) && $correctAns !== null) {
            $row['spr_correct_answers'] = is_array($correctAns) ? $correctAns : [$correctAns];
        }

        return $row;
    }

    /**
     * Human labels for each item field, used to build attribute names.
     *
     * @var array<string, string>
     */
    private const ITEM_FIELD_LABELS = [
        'stem' => 'stem',
        'question_type' => 'question type',
        'difficulty' => 'difficulty',
        'skill_domain' => 'skill domain',
        'skill_subdomain' => 'skill subdomain',
        'passage' => 'passage',
        'passage_id' => 'passage id',
        'paired_passage_id' => 'paired passage id',
        'choices' => 'answer choices',
        'correct_choice' => 'correct answer',
        'spr_correct_answers' => 'accepted answers',
        'spr_hint' => 'answer hint',
        'explanation' => 'explanation',
        'rationale_a' => 'rationale A',
        'rationale_b' => 'rationale B',
        'rationale_c' => 'rationale C',
        'rationale_d' => 'rationale D',
        'strategy_tip' => 'strategy tip',
        'common_mistakes' => 'common mistakes',
        'spr_hint_text' => 'answer hint',
        'is_pretest' => 'pretest flag',
        'calculator_allowed' => 'calculator flag',
        'expected_time' => 'expected time',
        'external_id' => 'external id',
        'media' => 'media',
    ];

    /**
     * Turn `items.1.stem` into `Question 2 stem`.
     *
     * Validation keys are zero-indexed and mean nothing to whoever wrote the
     * file, so "The items.1.stem field is required." sent teachers looking at
     * the wrong question.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    private function bulkItemAttributeNames(array $payload): array
    {
        $attributes = ['items' => 'questions', 'module_id' => 'destination module'];

        foreach (array_keys((array) ($payload['items'] ?? [])) as $index) {
            if (! is_int($index)) {
                continue;
            }

            foreach (self::ITEM_FIELD_LABELS as $field => $label) {
                $attributes["items.{$index}.{$field}"] = 'Question '.($index + 1).' '.$label;
            }

            foreach (['A', 'B', 'C', 'D'] as $ord => $choiceLabel) {
                $attributes["items.{$index}.choices.{$ord}.content"] = 'Question '.($index + 1).' choice '.$choiceLabel;
            }
        }

        return $attributes;
    }

    /**
     * Rule-specific messages. The defaults name the rule but never the accepted
     * values, so "The selected items.3.question_type is invalid." left the
     * author with no way to work out what to write instead.
     *
     * @return array<string, string>
     */
    private function bulkItemValidationMessages(): array
    {
        return [
            'module_id.required' => 'Choose the destination module before importing.',
            'module_id.exists' => 'The destination module no longer exists.',

            'items.required' => 'No questions found to import.',
            'items.array' => 'No questions found to import — expected a list under "items".',
            'items.min' => 'No questions found to import.',

            'items.*.stem.required' => ':attribute is missing. Every question needs stem text.',
            'items.*.question_type.required' => ':attribute is missing — use "multiple_choice" or "student_produced_response".',
            'items.*.question_type.in' => ':attribute must be "multiple_choice" or "student_produced_response".',
            'items.*.difficulty.in' => ':attribute must be "easy", "medium" or "hard".',
            'items.*.choices.array' => ':attribute must be a list, or an object like {"A": "...", "B": "...", "C": "...", "D": "..."}.',
            'items.*.spr_correct_answers.array' => ':attribute must be a list of strings, for example ["3", "3.0"].',
            'items.*.passage.array' => ':attribute must be passage text, or an object with a "content" key.',
            'items.*.passage_id.exists' => ':attribute points at a passage that does not exist.',
            'items.*.paired_passage_id.exists' => ':attribute points at a passage that does not exist.',
            'items.*.is_pretest.boolean' => ':attribute must be true or false (or 1 / 0).',
            'items.*.calculator_allowed.boolean' => ':attribute must be true or false (or 1 / 0).',
            'items.*.expected_time.integer' => ':attribute must be an integer (seconds).',
            'items.*.expected_time.min' => ':attribute must be greater than or equal to 0.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function singleItemRulesForIndex(int $index): array
    {
        $defs = [
            'stem' => 'required|string',
            'question_type' => 'required|in:multiple_choice,student_produced_response',
            'difficulty' => 'nullable|in:easy,medium,hard',
            'skill_domain' => 'nullable|string',
            'skill_subdomain' => 'nullable|string',
            'passage_id' => 'nullable|exists:passages,id',
            'paired_passage_id' => 'nullable|exists:paired_passages,id',
            'passage' => 'nullable|array',
            'choices' => 'nullable|array',
            'spr_correct_answers' => 'nullable|array',
            'correct_choice' => 'nullable|string|max:1',
            'explanation' => 'nullable|string',
            'rationale_a' => 'nullable|string',
            'rationale_b' => 'nullable|string',
            'rationale_c' => 'nullable|string',
            'rationale_d' => 'nullable|string',
            'strategy_tip' => 'nullable|string',
            'common_mistakes' => 'nullable|string',
            'spr_hint' => 'nullable|string',
            'calculator_allowed' => 'nullable|boolean',
            'is_pretest' => 'nullable|boolean',
            'expected_time' => 'nullable|integer|min:0',
            'external_id' => 'nullable|string|max:100',
            'question_id' => 'nullable|integer',
            'question_number' => 'nullable|integer|min:1',
            'position' => 'nullable|integer|min:1',
            'section_type' => 'nullable|in:reading_writing,math',
            'module_number' => 'nullable|integer|min:1',
            'difficulty_level' => 'nullable|in:standard,easy,hard',
            'irt_a' => 'nullable|numeric|min:0.01|max:10',
            'irt_b' => 'nullable|numeric|min:-6|max:6',
            'irt_c' => 'nullable|numeric|min:0|max:1',
        ];

        $rules = [];
        foreach ($defs as $field => $rule) {
            $rules["items.{$index}.{$field}"] = $rule;
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $passage
     */
    private function createPassageFromBulkArray(array $passage): Passage
    {
        $attrs = [
            'content' => $passage['content'],
            'passage_type' => $passage['passage_type'] ?? 'single',
            'genre' => $passage['genre'] ?? 'humanities',
        ];
        foreach (['source_title', 'source_author', 'source_year', 'word_count'] as $metaKey) {
            if (array_key_exists($metaKey, $passage) && $passage[$metaKey] !== null && $passage[$metaKey] !== '') {
                $attrs[$metaKey] = $metaKey === 'word_count' ? (int) $passage[$metaKey] : $passage[$metaKey];
            }
        }

        return Passage::create($attrs);
    }

    // ==========================================
    // CSV Parsing
    // ==========================================

    /**
     * Parse an UploadedFile CSV to pipeline payload directly.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public function parseCsvFileToPayload(UploadedFile $file, ?int $moduleId = null, int $startPosition = 1, bool $allowPartial = false, array $extra = []): array
    {
        if (! $file->isValid()) {
            throw ValidationException::withMessages([
                'csv_file' => ['The uploaded file is invalid.'],
            ]);
        }

        $raw = (string) file_get_contents($file->getRealPath());
        $items = $this->parseCsvToItems($raw, false, $allowPartial);

        $payload = array_merge($extra, [
            'start_position' => $startPosition,
            'items' => $items,
        ]);
        if ($moduleId !== null && $moduleId > 0 && empty($payload['test_id']) && empty($payload['create_new_test'])) {
            $payload['module_id'] = $moduleId;
        }

        return $payload;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function parseCsvToItems(string $raw, bool $tolerant = false, bool $allowPartial = false): array
    {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }

        $handle = fopen('php://memory', 'r+b');
        if ($handle === false) {
            throw ValidationException::withMessages([
                'csv_file' => ['Could not read CSV content.'],
            ]);
        }
        fwrite($handle, $raw);
        rewind($handle);

        $header = fgetcsv($handle);
        if ($header === false || $header === [null] || $header === ['']) {
            fclose($handle);
            throw ValidationException::withMessages([
                'csv_file' => ['CSV must include a header row.'],
            ]);
        }

        $headerMap = [];
        foreach ($header as $i => $col) {
            $key = strtolower(trim((string) $col));
            if ($key !== '') {
                $headerMap[$i] = $key;
            }
        }

        $items = [];
        $rowNum = 1;
        while (($row = fgetcsv($handle)) !== false) {
            $rowNum++;
            if ($this->csvRowIsEmpty($row)) {
                continue;
            }
            $assoc = [];
            foreach ($row as $i => $cell) {
                if (! isset($headerMap[$i])) {
                    continue;
                }
                $assoc[$headerMap[$i]] = $cell;
            }
            $items[] = $this->mapCsvRowToItem($assoc, $rowNum, $tolerant, $allowPartial);
        }
        fclose($handle);

        if ($items === [] && ! $tolerant) {
            throw ValidationException::withMessages([
                'csv_file' => ['No data rows found after the header.'],
            ]);
        }

        return $items;
    }

    /**
     * @param  array<int, string|null>  $row
     */
    private function csvRowIsEmpty(array $row): bool
    {
        foreach ($row as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, string|null>  $row
     * @return array<string, mixed>
     */
    private function mapCsvRowToItem(array $row, int $rowNum, bool $tolerant = false, bool $allowPartial = false): array
    {
        $errors = [];
        $g = fn (string $k) => $this->unescapeCsvFormulaCell(trim((string) ($row[$k] ?? '')));

        $questionType = $g('question_type');
        $difficulty = $g('difficulty');
        $skillDomain = $g('skill_domain');
        $stem = $g('stem');

        if (! $allowPartial && ($questionType === '' || $difficulty === '' || $skillDomain === '' || $stem === '')) {
            $missing = [];
            if ($questionType === '') {
                $missing[] = 'question_type';
            }
            if ($difficulty === '') {
                $missing[] = 'difficulty';
            }
            if ($skillDomain === '') {
                $missing[] = 'skill_domain';
            }
            if ($stem === '') {
                $missing[] = 'stem';
            }

            $errMsg = "Row {$rowNum}: " . implode(', ', $missing) . ' are required.';
            if (! $tolerant) {
                throw ValidationException::withMessages([
                    'csv_file' => [$errMsg],
                ]);
            }
            $errors[] = $errMsg;
        }

        $item = [];
        if (! $allowPartial || $questionType !== '') {
            $item['question_type'] = $questionType;
        }
        if (! $allowPartial || $difficulty !== '') {
            $item['difficulty'] = $difficulty;
        }
        if (! $allowPartial || $skillDomain !== '') {
            $item['skill_domain'] = $skillDomain;
        }
        if (! $allowPartial || $stem !== '') {
            $item['stem'] = $stem;
        }

        $opt = function (string $csvKey, string $itemKey) use (&$item, $g): void {
            $v = $g($csvKey);
            if ($v !== '') {
                $item[$itemKey] = $v;
            }
        };

        $opt('skill_subdomain', 'skill_subdomain');
        $opt('external_id', 'external_id');
        $opt('module', 'module');
        $opt('difficulty_level', 'difficulty_level');
        $opt('spr_hint', 'spr_hint');
        $opt('explanation', 'explanation');
        $opt('rationale_a', 'rationale_a');
        $opt('rationale_b', 'rationale_b');
        $opt('rationale_c', 'rationale_c');
        $opt('rationale_d', 'rationale_d');
        $opt('strategy_tip', 'strategy_tip');
        $opt('common_mistakes', 'common_mistakes');

        if ($g('section_type') !== '') {
            $secNorm = $this->normalizeSectionType($g('section_type'));
            $item['section_type'] = $secNorm ?? $g('section_type');
        }
        if ($g('module_number') !== '' && is_numeric($g('module_number'))) {
            $item['module_number'] = (int) $g('module_number');
        }
        if ($g('question_id') !== '' && is_numeric($g('question_id'))) {
            $item['question_id'] = (int) $g('question_id');
        }
        if ($g('is_pretest') !== '') {
            $item['is_pretest'] = $this->parseBool($g('is_pretest'));
        }
        if ($g('calculator_allowed') !== '') {
            $item['calculator_allowed'] = $this->parseBool($g('calculator_allowed'));
        }
        if ($g('expected_time') !== '' && is_numeric($g('expected_time'))) {
            $item['expected_time'] = (int) $g('expected_time');
        } elseif ($g('time_expected') !== '' && is_numeric($g('time_expected'))) {
            $item['expected_time'] = (int) $g('time_expected');
        }
        if ($g('question_number') !== '' && is_numeric($g('question_number'))) {
            $item['question_number'] = (int) $g('question_number');
        }
        if ($g('position') !== '' && is_numeric($g('position'))) {
            $item['position'] = (int) $g('position');
        }
        if ($g('passage_id') !== '' && is_numeric($g('passage_id'))) {
            $item['passage_id'] = (int) $g('passage_id');
        }
        if ($g('paired_passage_id') !== '' && is_numeric($g('paired_passage_id'))) {
            $item['paired_passage_id'] = (int) $g('paired_passage_id');
        }
        foreach (['irt_a', 'irt_b', 'irt_c'] as $irtField) {
            if ($g($irtField) !== '' && is_numeric($g($irtField))) {
                $item[$irtField] = (float) $g($irtField);
            }
        }
        $irtCal = strtolower($g('irt_calibration_status'));
        if (in_array($irtCal, ['provisional', 'calibrated'], true)) {
            $item['irt_calibration_status'] = $irtCal;
        }

        $passageContent = $g('passage_content');
        if ($passageContent !== '') {
            $passage = ['content' => $passageContent];
            foreach (['passage_type', 'genre', 'word_count', 'source_title', 'source_author', 'source_year'] as $suffix) {
                $ck = 'passage_'.$suffix;
                $val = $g($ck);
                if ($val === '') {
                    continue;
                }
                if ($suffix === 'word_count' || $suffix === 'source_year') {
                    if (is_numeric($val)) {
                        $passage[$suffix] = (int) $val;
                    }
                } else {
                    $passage[$suffix] = $val;
                }
            }
            $item['passage'] = $passage;
        }

        $labels = ['A', 'B', 'C', 'D'];
        $choices = [];
        foreach ($labels as $idx => $label) {
            $lk = 'choice_'.strtolower($label).'_label';
            $ck = 'choice_'.strtolower($label).'_content';
            $content = $g($ck);
            if ($content === '') {
                continue;
            }
            $lbl = $g($lk);
            if ($lbl === '') {
                $lbl = $label;
            }
            $choices[] = [
                'label' => $lbl,
                'content' => $content,
                'is_correct' => false,
                'order' => $idx + 1,
            ];
        }

        $correct = strtoupper($g('correct_choice'));
        if ($correct !== '') {
            $item['correct_choice'] = $correct;
        }

        $sprRaw = $g('spr_correct_answers');
        if ($sprRaw !== '') {
            $answers = array_values(array_filter(array_map('trim', preg_split('/[,;|]/', $sprRaw) ?: []), fn ($v) => $v !== ''));
            if ($answers === []) {
                $errMsg = "Row {$rowNum}: spr_correct_answers could not be parsed.";
                if (! $tolerant) {
                    throw ValidationException::withMessages(['csv_file' => [$errMsg]]);
                }
                $errors[] = $errMsg;
            } else {
                $item['spr_correct_answers'] = $answers;
            }
        }

        if ($questionType === Question::TYPE_MCQ) {
            if ($choices === [] && ! $allowPartial) {
                $errMsg = "Row {$rowNum}: multiple_choice requires at least one choice_*_content column with text.";
                if (! $tolerant) {
                    throw ValidationException::withMessages(['csv_file' => [$errMsg]]);
                }
                $errors[] = $errMsg;
            }
            if ($correct === '' && ! $allowPartial) {
                $errMsg = "Row {$rowNum}: correct_choice is required for multiple_choice (A, B, C, or D).";
                if (! $tolerant) {
                    throw ValidationException::withMessages(['csv_file' => [$errMsg]]);
                }
                $errors[] = $errMsg;
            }
        } elseif ($questionType === Question::TYPE_SPR && $sprRaw === '' && ! $allowPartial) {
            $errMsg = "Row {$rowNum}: spr_correct_answers is required for student_produced_response (use | to separate multiple accepted answers).";
            if (! $tolerant) {
                throw ValidationException::withMessages(['csv_file' => [$errMsg]]);
            }
            $errors[] = $errMsg;
        }

        if ($questionType !== Question::TYPE_SPR && $choices !== []) {
            $marked = false;
            if ($correct !== '') {
                foreach ($choices as $idx => $c) {
                    $lab = strtoupper((string) $c['label']);
                    if ($lab === $correct || strtoupper(substr($lab, 0, 1)) === $correct) {
                        $choices[$idx]['is_correct'] = true;
                        $marked = true;
                        break;
                    }
                }
            }
            if ($questionType === Question::TYPE_MCQ && $correct !== '' && ! $marked) {
                $errMsg = "Row {$rowNum}: correct_choice must match a choice label (e.g. A).";
                if (! $tolerant) {
                    throw ValidationException::withMessages(['csv_file' => [$errMsg]]);
                }
                $errors[] = $errMsg;
            }
            $item['choices'] = $choices;
        }

        if ($tolerant) {
            $item['errors'] = $errors;
        }

        return $item;
    }

    private function parseBool(string $v): bool
    {
        $n = strtolower(trim($v));

        return in_array($n, ['1', 'true', 'yes', 'y'], true);
    }

    // ==========================================
    // Round-Trip Exports (JSON / CSV / ZIP)
    // ==========================================

    private const EXPORT_CSV_HEADERS = [
        'question_id', 'external_id', 'section_type', 'module_number', 'difficulty_level',
        'question_number', 'question_type', 'difficulty', 'skill_domain', 'skill_subdomain',
        'is_pretest', 'calculator_allowed', 'expected_time', 'irt_a', 'irt_b', 'irt_c', 'irt_calibration_status',
        'stem', 'passage_content', 'passage_type', 'passage_genre',
        'passage_source_title', 'passage_source_author', 'passage_source_year', 'passage_word_count',
        'choice_a_content', 'choice_b_content', 'choice_c_content', 'choice_d_content',
        'correct_choice', 'spr_correct_answers', 'spr_hint',
        'explanation', 'rationale_a', 'rationale_b', 'rationale_c', 'rationale_d',
        'strategy_tip', 'common_mistakes',
    ];

    /**
     * @return list<array<string, mixed>>
     */
    private function exportModuleItems(Module $module): array
    {
        $questions = $module->questions()
            ->with(['passage', 'answerChoices', 'sprCorrectAnswers', 'explanation'])
            ->orderBy('module_questions.position')
            ->get();

        $items = [];
        foreach ($questions as $idx => $question) {
            $items[] = $this->questionToImportArray($question, [
                'module_number' => (int) $module->module_number,
                'difficulty_level' => (string) $module->difficulty_level,
                'position' => (int) ($question->pivot->position ?? ($idx + 1)),
            ]);
        }

        return $items;
    }

    /**
     * @return array{filename: string, mime: string, content: ?string, temp_path: ?string}
     */
    public function exportModule(Module $module, string $format = 'json'): array
    {
        $module->loadMissing(['section', 'sections']);
        $items = $this->exportModuleItems($module);

        $safeSlug = Str::slug($module->key ?: 'module-'.$module->id) ?: 'module-'.$module->id;

        return $this->exportItemsBundle($items, $format, $safeSlug, [
            'format_version' => 2,
            'module' => [
                'id' => $module->id,
                'key' => $module->key,
                'section_type' => $this->testManagement->resolveModuleSection($module)?->type,
                'module_number' => (int) $module->module_number,
                'difficulty_level' => $module->difficulty_level,
                'duration_minutes' => (int) $module->duration_minutes,
                'total_questions' => (int) $module->total_questions,
            ],
        ]);
    }

    /**
     * @return array{filename: string, mime: string, content: ?string, temp_path: ?string}
     */
    public function exportTest(Test $test, string $format = 'json'): array
    {
        $test->loadMissing([
            'sections' => fn ($q) => $q->orderBy('order'),
            'sections.modules' => fn ($q) => $q->orderBy('module_number')->orderBy('order'),
        ]);

        $items = [];
        foreach ($test->sections as $section) {
            foreach ($section->modules as $module) {
                array_push($items, ...$this->exportModuleItems($module));
            }
        }

        $safeSlug = Str::slug($test->title ?: 'test-'.$test->id) ?: 'test-'.$test->id;

        return $this->exportItemsBundle($items, $format, $safeSlug, [
            'format_version' => 2,
            'test' => [
                'id' => $test->id,
                'title' => $test->title,
                'test_type' => $test->test_type,
                'break_duration_minutes' => (int) $test->break_duration_minutes,
            ],
        ]);
    }

    /**
     * @param  iterable<int, Question>  $questions
     * @param  array<string, mixed>  $meta
     * @return array{filename: string, mime: string, content: ?string, temp_path: ?string}
     */
    public function exportQuestions(iterable $questions, string $format = 'json', array $meta = []): array
    {
        $items = [];
        foreach ($questions as $question) {
            $moduleMeta = null;
            if ($question->hasAttribute('question_number') && is_numeric($question->getAttribute('question_number'))) {
                $moduleMeta = ['position' => (int) $question->getAttribute('question_number')];
            }
            $items[] = $this->questionToImportArray($question, $moduleMeta);
        }

        return $this->exportItemsBundle($items, $format, 'questions-export', array_merge(['format_version' => 2], $meta));
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $meta
     * @return array{filename: string, mime: string, content: ?string, temp_path: ?string}
     */
    private function exportItemsBundle(array $items, string $format, string $baseFilename, array $meta = []): array
    {
        $fmt = in_array($format, ['json', 'csv', 'zip'], true) ? $format : 'json';

        if ($fmt === 'zip') {
            if (! class_exists('ZipArchive')) {
                throw new \RuntimeException('PHP ZipArchive extension is required for ZIP export.');
            }
            $this->cleanupExpiredExportZips();
            [$zipItems, $mediaFiles] = $this->rewriteItemsMediaForZip($items);
            $json = (string) json_encode(array_merge($meta, ['items' => $zipItems]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            Storage::disk('local')->makeDirectory('temp/exports');
            $zipPath = Storage::disk('local')->path('temp/exports/sat_export_'.Str::random(12).'.zip');
            $zip = new ZipArchive();
            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Unable to create export ZIP archive.');
            }
            $zip->addFromString('questions.json', $json);
            foreach ($mediaFiles as $zipEntryName => $bytes) {
                $zip->addFromString('images/'.$zipEntryName, $bytes);
            }
            if ($zip->close() !== true) {
                @unlink($zipPath);
                throw new \RuntimeException('Unable to finalize export ZIP archive.');
            }

            return [
                'filename' => "{$baseFilename}.zip",
                'mime' => 'application/zip',
                'content' => null,
                'temp_path' => $zipPath,
            ];
        }

        if ($fmt === 'csv') {
            return [
                'filename' => "{$baseFilename}.csv",
                'mime' => 'text/csv; charset=UTF-8',
                'content' => $this->renderItemsAsCsv($items),
                'temp_path' => null,
            ];
        }

        return [
            'filename' => "{$baseFilename}.json",
            'mime' => 'application/json; charset=UTF-8',
            'content' => (string) json_encode(array_merge($meta, ['items' => $items]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'temp_path' => null,
        ];
    }

    /**
     * Rewrite local `/media/...`, HTML `<img>`, and inline `data:image/*;base64,...`
     * references into `[Media:...]` placeholders and return `entryName => bytes`.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{0: list<array<string, mixed>>, 1: array<string, string>}
     */
    private function rewriteItemsMediaForZip(array $items): array
    {
        $mediaFiles = [];

        $resolveMediaUrl = function (string $rawUrl) use (&$mediaFiles): ?string {
            $trimmed = trim($rawUrl);
            if ($trimmed === '') {
                return null;
            }

            if (preg_match('/^data:image\/(png|jpe?g|gif|webp|svg\+xml);base64,([A-Za-z0-9+\/=\s]+)$/i', $trimmed, $dataMatch)) {
                $decoded = base64_decode((string) preg_replace('/\s+/', '', $dataMatch[2]), true);
                if ($decoded === false || $decoded === '') {
                    return null;
                }
                $sub = strtolower($dataMatch[1]);
                $ext = match ($sub) {
                    'jpeg' => 'jpg',
                    'svg+xml' => 'svg',
                    default => $sub,
                };
                $entryName = 'embedded_'.substr(sha1($decoded), 0, 16).'.'.$ext;
                $mediaFiles[$entryName] = $decoded;

                return "[Media:{$entryName}]";
            }

            $host = parse_url($trimmed, PHP_URL_HOST);
            if ($host !== null && ! QuestionMediaUrl::isAppHost($host)) {
                return null;
            }
            $path = parse_url($trimmed, PHP_URL_PATH) ?: $trimmed;
            if (! preg_match('#^/(?:storage/)?media/([A-Za-z0-9._-]+)$#', $path, $fnMatch)) {
                return null;
            }

            $filename = $fnMatch[1];
            if (basename($filename) !== $filename || str_contains($filename, '..')) {
                return null;
            }
            $bytes = Storage::disk('public')->get('media/'.$filename);
            if ($bytes === null) {
                return null;
            }
            $mediaFiles[$filename] = $bytes;

            return "[Media:{$filename}]";
        };

        $rewriteText = function (mixed $value) use ($resolveMediaUrl): mixed {
            if (! is_string($value) || $value === '') {
                return $value;
            }

            $rewritten = preg_replace_callback(
                '/!\[([^\]]*)\]\(([^)\s]+)(?:\s+[^)]*)?\)/',
                fn (array $m): string => $resolveMediaUrl($m[2]) ?? $m[0],
                $value
            );

            return preg_replace_callback(
                '/<img\b[^>]*\bsrc\s*=\s*(["\'])([^"\']+)\1[^>]*>/i',
                fn (array $m): string => $resolveMediaUrl($m[2]) ?? $m[0],
                (string) $rewritten
            );
        };

        foreach ($items as $i => $item) {
            $items[$i] = $this->mapItemTextFields($item, fn (string $text): string => (string) $rewriteText($text));
        }

        return [$items, $mediaFiles];
    }

    /**
     * Stream an exported JSON, CSV, or temporary ZIP bundle as an HTTP attachment.
     *
     * @param  array{filename: string, mime: string, content: ?string, temp_path: ?string}  $bundle
     */
    public function toDownloadResponse(array $bundle): Response
    {
        if ($bundle['temp_path'] !== null) {
            return response()->download($bundle['temp_path'], $bundle['filename'], [
                'Content-Type' => $bundle['mime'],
            ])->deleteFileAfterSend(true);
        }

        return response((string) $bundle['content'], 200, [
            'Content-Type' => $bundle['mime'],
            'Content-Disposition' => 'attachment; filename="'.$bundle['filename'].'"',
        ]);
    }

    /** @param list<array<string, mixed>> $items */
    private function renderItemsAsCsv(array $items): string
    {
        $handle = fopen('php://memory', 'r+b');
        if ($handle === false) {
            throw new \RuntimeException('Failed creating CSV output buffer.');
        }

        fputcsv($handle, self::EXPORT_CSV_HEADERS);

        foreach ($items as $item) {
            $choiceMap = [];
            foreach ((array) ($item['choices'] ?? []) as $ch) {
                $lbl = strtoupper((string) ($ch['label'] ?? ''));
                if ($lbl !== '') {
                    $choiceMap[$lbl] = (string) ($ch['content'] ?? '');
                }
            }

            $passage = is_array($item['passage'] ?? null) ? $item['passage'] : [];
            $row = [
                $item['question_id'] ?? '',
                $item['external_id'] ?? '',
                $item['section_type'] ?? '',
                $item['module_number'] ?? '',
                $item['difficulty_level'] ?? '',
                $item['question_number'] ?? ($item['position'] ?? ''),
                $item['question_type'] ?? '',
                $item['difficulty'] ?? '',
                $item['skill_domain'] ?? '',
                $item['skill_subdomain'] ?? '',
                isset($item['is_pretest']) ? ((bool) $item['is_pretest'] ? '1' : '0') : '0',
                isset($item['calculator_allowed']) ? ((bool) $item['calculator_allowed'] ? '1' : '0') : '1',
                $item['expected_time'] ?? '',
                $item['irt_a'] ?? '',
                $item['irt_b'] ?? '',
                $item['irt_c'] ?? '',
                $item['irt_calibration_status'] ?? '',
                $item['stem'] ?? '',
                $passage['content'] ?? '',
                $passage['passage_type'] ?? '',
                $passage['genre'] ?? '',
                $passage['source_title'] ?? '',
                $passage['source_author'] ?? '',
                $passage['source_year'] ?? '',
                $passage['word_count'] ?? '',
                $choiceMap['A'] ?? '',
                $choiceMap['B'] ?? '',
                $choiceMap['C'] ?? '',
                $choiceMap['D'] ?? '',
                $item['correct_choice'] ?? '',
                implode('|', array_map('strval', (array) ($item['spr_correct_answers'] ?? []))),
                $item['spr_hint'] ?? '',
                $item['explanation'] ?? '',
                $item['rationale_a'] ?? '',
                $item['rationale_b'] ?? '',
                $item['rationale_c'] ?? '',
                $item['rationale_d'] ?? '',
                $item['strategy_tip'] ?? '',
                $item['common_mistakes'] ?? '',
            ];
            fputcsv($handle, array_map($this->escapeCsvFormulaCell(...), $row));
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return "\xEF\xBB\xBF".$csv;
    }

    private function escapeCsvFormulaCell(mixed $value): string
    {
        $str = (string) $value;
        if ($str !== '' && in_array($str[0], ['=', '@', "\t", "\r"], true)) {
            return "'".$str;
        }

        return $str;
    }

    private function unescapeCsvFormulaCell(string $value): string
    {
        if (strlen($value) >= 2 && $value[0] === "'" && in_array($value[1], ['=', '@', "\t", "\r"], true)) {
            return substr($value, 1);
        }

        return $value;
    }

    private function cleanupExpiredExportZips(): void
    {
        try {
            if (! Storage::disk('local')->exists('temp/exports')) {
                return;
            }
            $cutoff = now()->subHours(2)->getTimestamp();
            foreach (Storage::disk('local')->files('temp/exports') as $file) {
                if (Storage::disk('local')->lastModified($file) < $cutoff) {
                    Storage::disk('local')->delete($file);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Failed cleaning expired export ZIPs', ['error' => $e->getMessage()]);
        }
    }
}
