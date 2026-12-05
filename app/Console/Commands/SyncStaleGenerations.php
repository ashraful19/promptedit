<?php

namespace App\Console\Commands;

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Services\Pixelforge\GenerationUpdater;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * Webhook delivery isn't guaranteed, so generations that have been quiet for a while
 * are fetched from Pixelforge directly. Runs every minute from the scheduler.
 *
 * Generations that never left our own queue (a lost or failed dispatch) are queued
 * again; their Idempotency-Key makes that safe even if the first attempt got through.
 */
#[Signature('generations:sync {--older-than=120 : Seconds without an update before a generation is polled}')]
#[Description('Poll Pixelforge for generations whose webhooks may have been lost')]
class SyncStaleGenerations extends Command
{
    /** Leaves most of the 60 requests/minute for new generations. */
    private const BATCH_SIZE = 20;

    /** Well past the submit job's own retry window, so we don't race a job that is still waiting. */
    private const STUCK_PENDING_MINUTES = SubmitGeneration::RETRY_FOR_MINUTES + 5;

    public function handle(PixelforgeClient $pixelforge, GenerationUpdater $updater): int
    {
        $stale = Generation::query()
            ->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Processing])
            ->whereNotNull('pixelforge_id')
            ->where('updated_at', '<', now()->subSeconds((int) $this->option('older-than')))
            ->oldest('updated_at')
            ->limit(self::BATCH_SIZE)
            ->get();

        foreach ($stale as $generation) {
            try {
                $updater->applyRemote($pixelforge->generation($generation->pixelforge_id));
            } catch (Throwable $e) {
                report($e);

                if ($e instanceof RequestException && $e->response->status() === 429) {
                    break; // out of request budget; the rest wait for the next run
                }

                // Push it to the back of the queue so one broken generation can't block the others every run.
                $generation->touch();
            }
        }

        $stuck = Generation::query()
            ->where('status', GenerationStatus::Pending)
            ->where('updated_at', '<', now()->subMinutes(self::STUCK_PENDING_MINUTES))
            ->get();

        foreach ($stuck as $generation) {
            $generation->touch(); // wait another full window before trying again
            SubmitGeneration::dispatch($generation);
        }

        $this->info("Checked {$stale->count()} generation(s), re-queued {$stuck->count()}.");

        return self::SUCCESS;
    }
}
