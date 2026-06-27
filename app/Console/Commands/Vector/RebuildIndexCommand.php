<?php

namespace App\Console\Commands\Vector;

use App\Jobs\Crawl\IndexDocumentJob;
use App\Models\Chunk;
use App\Models\Document;
use App\Models\Source;
use App\Services\Vector\Contracts\QdrantClient;
use App\Services\Vector\EmbedModelDimensions;
use Illuminate\Console\Command;

/**
 * Operator recovery flow for embedding-model changes.
 *
 * Buyer-reported (whispbar, 2026-05-15): switching
 * CLOUDFLARE_EMBED_MODEL from bge-base (768 dim) to bge-m3 (1024 dim)
 * without recreating the Vectorize index produced
 *   "expected 768 dimensions, and got 1024 dimensions"
 * on every CrawlPageJob → IndexDocumentJob, blocking the entire
 * knowledge-base indexing pipeline. This command:
 *
 *   1. Drops the existing Vectorize index.
 *   2. Drops every local Chunk row and resets each Source to
 *      `status = pending` (so the UI shows the re-index in progress).
 *   3. Re-provisions the index at the dimension that matches the
 *      configured embedding model (resolved through
 *      `EmbedModelDimensions::resolveExpectedDim()`).
 *   4. Re-dispatches `IndexDocumentJob` for every Document that
 *      still has parseable text persisted on disk.
 *
 * Confirmation prompt by default; pass `--force` for automation.
 */
class RebuildIndexCommand extends Command
{
    protected $signature = 'vector:rebuild-index
                            {--force : Skip the confirmation prompt}
                            {--confirm-production : Required when APP_ENV=production to authorize destructive drop+delete on live data}
                            {--dim= : Override the target dimension (otherwise resolved from the configured embedding model)}';

    protected $description = 'Drop + recreate the Vectorize index at the configured embedding model\'s dimension, then re-index every Source';

    public function handle(QdrantClient $vector): int
    {
        $collection = (string) config('services.vector_collection', 'pitchbar-chunks');
        $dim = $this->option('dim') !== null
            ? (int) $this->option('dim')
            : EmbedModelDimensions::resolveExpectedDim();

        if ($dim <= 0) {
            $this->error("Resolved dimension is {$dim}; refusing to provision a zero-dim index.");

            return self::FAILURE;
        }

        // Production requires --force AND --confirm-production — this
        // command drops the Vectorize index + every Chunk row.
        if (app()->isProduction() && $this->option('force') && ! $this->option('confirm-production')) {
            $this->error('Refusing to run in production with --force unless --confirm-production is ALSO passed.');
            $this->line('This command DROPS the Vectorize index and DELETES every Chunk row — losing it costs a re-crawl of every Source.');

            return self::FAILURE;
        }

        $documentCount = Document::query()->withoutGlobalScopes()->count();
        $chunkCount = Chunk::query()->withoutGlobalScopes()->count();

        $this->line("Vectorize collection : <fg=cyan>{$collection}</>");
        $this->line("Target dimension     : <fg=cyan>{$dim}</>");
        $this->line("Documents on disk    : <fg=yellow>{$documentCount}</>");
        $this->line("Local chunks         : <fg=yellow>{$chunkCount}</>");
        $this->newLine();
        $this->warn('This will DROP the Vectorize index, DELETE every local chunk row, mark every Source as pending, and queue a re-index job per document.');

        if (! $this->option('force') && ! $this->confirm('Proceed?', false)) {
            $this->info('Aborted.');

            return self::SUCCESS;
        }

        $this->line('Dropping Vectorize index…');
        $vector->dropCollection($collection);

        $this->line('Re-creating index at the target dimension…');
        $vector->ensureCollection($collection, $dim);

        $this->line('Clearing local Chunk rows…');
        Chunk::query()->withoutGlobalScopes()->delete();

        $this->line('Resetting sources to pending…');
        Source::query()->withoutGlobalScopes()->update([
            'status' => 'pending',
            'error' => null,
        ]);

        $this->line('Re-dispatching IndexDocumentJob per document…');
        $bar = $this->output->createProgressBar($documentCount);
        $bar->start();
        $queued = 0;

        Document::query()
            ->withoutGlobalScopes()
            ->select(['id', 'url', 'text_path', 'source_id'])
            ->chunkById(200, function ($docs) use (&$queued, $bar): void {
                foreach ($docs as $doc) {
                    $text = $this->loadDocumentText($doc);
                    if ($text === null) {
                        $bar->advance();

                        continue;
                    }

                    IndexDocumentJob::dispatch($doc->id, $text)->onQueue('index');
                    $queued++;
                    $bar->advance();
                }
            });

        $bar->finish();
        $this->newLine(2);
        $this->info("Done. Queued {$queued}/{$documentCount} re-index jobs onto the 'index' queue.");
        $this->line('Watch the queue worker — the Knowledge view will refill as each document is re-embedded.');

        return self::SUCCESS;
    }

    /**
     * Re-acquire the text we need to feed IndexDocumentJob. Documents
     * uploaded as files persist their parsed text under text_path on
     * disk; URL-based documents need a re-crawl, which the operator
     * can trigger separately. Returns null when no text is available.
     */
    private function loadDocumentText(Document $doc): ?string
    {
        if (is_string($doc->text_path) && $doc->text_path !== ''
            && file_exists(storage_path('app/'.$doc->text_path))) {
            $text = @file_get_contents(storage_path('app/'.$doc->text_path));

            return $text === false ? null : $text;
        }

        return null;
    }
}
