<?php

namespace App\Console\Commands;

use App\Support\LatexNormalizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Rewrites stored question content from legacy double-backslash LaTeX to plain
 * LaTeX, and optionally converts legacy inline `$$...$$` spans to `$...$`.
 *
 * Writes go through the query builder rather than Eloquent on purpose: this
 * changes how content is spelled, not what it says, so content lock
 * immutability checks must not block it.
 */
class NormalizeStoredLatex extends Command
{
    protected $signature = 'content:normalize-latex
                            {--apply : Write the changes (default is a dry run)}
                            {--inline-delimiters : Also convert legacy inline $$...$$ spans to $...$}
                            {--include-snapshots : Include published snapshot rows (default skips snapshots)}
                            {--include-community : Also scan forum threads/replies and markdown blog posts}
                            {--samples=5 : How many before/after examples to print}';

    protected $description = 'Rewrite legacy double-backslash LaTeX (and optionally inline $$...$$ delimiters) in stored content';

    /**
     * @var array<string, list<string>>
     */
    private const TARGETS = [
        'questions' => ['stem', 'spr_hint'],
        'answer_choices' => ['content'],
        'question_explanations' => [
            'explanation',
            'rationale_a',
            'rationale_b',
            'rationale_c',
            'rationale_d',
            'strategy_tip',
            'common_mistakes',
        ],
        'passages' => ['content'],
    ];

    /**
     * @var array<string, list<string>>
     */
    private const COMMUNITY_TARGETS = [
        'forum_threads' => ['body'],
        'forum_replies' => ['body'],
        'blog_posts' => ['body'],
    ];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $inlineDelimiters = (bool) $this->option('inline-delimiters');
        $includeSnapshots = (bool) $this->option('include-snapshots');
        $includeCommunity = (bool) $this->option('include-community');
        $sampleBudget = max(0, (int) $this->option('samples'));

        $targets = $includeCommunity ? array_merge(self::TARGETS, self::COMMUNITY_TARGETS) : self::TARGETS;

        $changes = [];
        $rowsScanned = 0;
        $rowsUpdated = 0;
        $samples = [];
        $backupHandle = null;
        $backupPath = null;

        try {
            foreach ($targets as $table => $columns) {
                $query = DB::table($table)->select(array_merge(['id'], $columns));

                if ($table === 'blog_posts') {
                    $query->where('body_format', 'markdown');
                } elseif (! $includeSnapshots) {
                    // Maintenance normalization skips published snapshots unless explicitly opted in.
                    if ($table === 'questions') {
                        $query->where('is_snapshot', false);
                    } elseif ($table === 'answer_choices' || $table === 'question_explanations') {
                        $query->whereNotExists(function ($sub) use ($table): void {
                            $sub->select(DB::raw(1))
                                ->from('questions')
                                ->whereColumn('questions.id', "{$table}.question_id")
                                ->where('questions.is_snapshot', true);
                        });
                    } elseif ($table === 'passages') {
                        $query->whereNotExists(function ($sub): void {
                            $sub->select(DB::raw(1))
                                ->from('questions')
                                ->where(function ($match): void {
                                    $match->whereColumn('questions.passage_id', 'passages.id')
                                        ->orWhereColumn('questions.paired_passage_id', 'passages.id');
                                })
                                ->where('questions.is_snapshot', true);
                        });
                    }
                }

                $forceInlineSingleLine = $table === 'answer_choices';

                $query->chunkById(500, function ($rows) use (
                    $table,
                    $columns,
                    $apply,
                    $inlineDelimiters,
                    $forceInlineSingleLine,
                    $sampleBudget,
                    &$changes,
                    &$rowsScanned,
                    &$rowsUpdated,
                    &$samples,
                    &$backupHandle,
                    &$backupPath
                ): void {
                    $chunkUpdates = [];
                    $chunkBackups = [];

                    foreach ($rows as $row) {
                        $rowsScanned++;
                        $updates = [];
                        $originals = [];

                        foreach ($columns as $column) {
                            $original = $row->$column;
                            if (! is_string($original) || ! str_contains($original, '$')) {
                                continue;
                            }

                            $rewritten = LatexNormalizer::rewriteStoredContent($original);
                            if ($inlineDelimiters) {
                                $rewritten = LatexNormalizer::convertInlineDoubleDollars($rewritten, $forceInlineSingleLine);
                            }

                            if ($rewritten === $original) {
                                continue;
                            }

                            $updates[$column] = $rewritten;
                            $originals[$column] = $original;
                            $changes["{$table}.{$column}"] = ($changes["{$table}.{$column}"] ?? 0) + 1;

                            if (count($samples) < $sampleBudget) {
                                $samples[] = [
                                    'location' => "{$table}#{$row->id}.{$column}",
                                    'before' => $original,
                                    'after' => $rewritten,
                                ];
                            }
                        }

                        if ($updates !== []) {
                            $rowsUpdated++;
                            $chunkUpdates[] = ['id' => $row->id, 'updates' => $updates];
                            $chunkBackups[] = ['table' => $table, 'id' => $row->id, 'original' => $originals];
                        }
                    }

                    if (! $apply || $chunkUpdates === []) {
                        return;
                    }

                    if ($backupHandle === null) {
                        [$backupHandle, $backupPath] = $this->openBackupStream($inlineDelimiters);
                    }

                    foreach ($chunkBackups as $entry) {
                        fwrite($backupHandle, json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
                    }
                    fflush($backupHandle);

                    DB::transaction(function () use ($table, $chunkUpdates): void {
                        foreach ($chunkUpdates as $change) {
                            DB::table($table)
                                ->where('id', $change['id'])
                                ->update($change['updates']);
                        }
                    });
                });
            }
        } finally {
            if (is_resource($backupHandle)) {
                fclose($backupHandle);
            }
        }

        $this->reportPlan($rowsScanned, $changes, $samples);

        if ($rowsUpdated === 0) {
            $this->info('Nothing to rewrite — stored content is already normalized.');

            return self::SUCCESS;
        }

        if (! $apply) {
            $this->newLine();
            $this->comment('Dry run. Re-run with --apply to write these changes.');

            return self::SUCCESS;
        }

        if ($backupPath !== null) {
            $this->line("Backup written to: {$backupPath}");
        }
        $this->info("{$rowsUpdated} row(s) rewritten.");

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $changes
     * @param  list<array{location: string, before: string, after: string}>  $samples
     */
    private function reportPlan(int $rowsScanned, array $changes, array $samples): void
    {
        $this->info("Scanned {$rowsScanned} row(s).");

        if ($changes === []) {
            return;
        }

        $this->newLine();
        $this->table(
            ['Column', 'Rows to rewrite'],
            collect($changes)->map(fn (int $count, string $column) => [$column, $count])->values()->all()
        );

        foreach ($samples as $sample) {
            $this->newLine();
            $this->line("<comment>{$sample['location']}</comment>");
            $this->line('  before: '.$this->excerpt($sample['before']));
            $this->line('  after:  '.$this->excerpt($sample['after']));
        }
    }

    private function excerpt(string $value): string
    {
        $collapsed = preg_replace('/\s+/', ' ', $value) ?? $value;

        return mb_strimwidth($collapsed, 0, 160, '…');
    }

    /**
     * Open a JSONL backup stream on the local disk so chunks flush incrementally
     * without buffering the whole database in memory.
     *
     * @return array{0: resource, 1: string}
     */
    private function openBackupStream(bool $inlineDelimiters): array
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory('latex-normalization');
        $prefix = $inlineDelimiters ? 'inline-delimiters-' : '';
        $relativePath = 'latex-normalization/'.$prefix.now()->format('Y-m-d_His').'.jsonl';
        $absolutePath = $disk->path($relativePath);

        $handle = fopen($absolutePath, 'wb');
        if ($handle === false) {
            throw new \RuntimeException("Unable to open backup file for writing: {$absolutePath}");
        }

        return [$handle, $absolutePath];
    }
}
