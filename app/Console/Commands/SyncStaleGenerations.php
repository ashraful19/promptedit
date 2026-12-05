<?php

namespace App\Console\Commands;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Services\Pixelforge\GenerationUpdater;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\HttpClientException;

/**
 * Webhook delivery isn't guaranteed, so generations that have been quiet for a while
 * are fetched from Pixelforge directly. Runs every minute from the scheduler.
 */
#[Signature('generations:sync {--older-than=120 : Seconds without an update before a generation is polled}')]
#[Description('Poll Pixelforge for generations whose webhooks may have been lost')]
class SyncStaleGenerations extends Command
{
    /** Leaves most of the 60 requests/minute for new generations. */
    private const BATCH_SIZE = 20;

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
            } catch (HttpClientException $e) {
                report($e);
            }
        }

        $this->info("Checked {$stale->count()} generation(s).");

        return self::SUCCESS;
    }
}
