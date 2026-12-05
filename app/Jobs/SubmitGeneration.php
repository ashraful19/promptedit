<?php

namespace App\Jobs;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Services\Pixelforge\GenerationUpdater;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends a generation to Pixelforge, waiting out rate limits and overloads.
 *
 * Every attempt reuses the generation's Idempotency-Key, so a retry after a timeout
 * can never create (or bill) a second generation.
 */
class SubmitGeneration implements ShouldQueue
{
    use Queueable;

    /** About three minutes of backing off: long enough to wait for a concurrency slot, short enough to tell the user. */
    public int $tries = 8;

    private const MESSAGES = [
        'content_policy_violation' => 'Pixelforge rejected this prompt under its content policy.',
        'daily_limit_exceeded' => 'Our daily Pixelforge limit is used up. Please try again tomorrow (UTC).',
        'invalid_api_key' => 'Image generation is misconfigured on our side. Please try again later.',
    ];

    public function __construct(public Generation $generation) {}

    public function handle(PixelforgeClient $pixelforge, GenerationUpdater $updater): void
    {
        if ($this->generation->refresh()->status !== GenerationStatus::Pending) {
            return; // Already accepted: Pixelforge's webhook can arrive before our create call returns.
        }

        try {
            $response = $pixelforge->createGeneration($this->generation->toPixelforgeRequest(), $this->generation->idempotency_key);
        } catch (ConnectionException) {
            $this->release($this->retryDelay());

            return;
        }

        if ($response->successful()) {
            $updater->applyRemote($response->json());

            return;
        }

        $code = $response->json('error.code');

        // Rate limits, concurrency limits and overloads are temporary. The daily quota is not.
        if ($response->serverError() || ($response->status() === 429 && $code !== 'daily_limit_exceeded')) {
            $this->release(max((int) $response->header('Retry-After'), $this->retryDelay()));

            return;
        }

        if ($code === 'invalid_api_key') {
            Log::critical('Pixelforge rejected our API key.');
        }

        $updater->failLocally(
            $this->generation,
            $code ?? "http_{$response->status()}",
            self::MESSAGES[$code] ?? $response->json('error.message') ?? 'Pixelforge rejected the request.',
        );
    }

    /** Runs once all attempts are used up. */
    public function failed(?Throwable $exception): void
    {
        app(GenerationUpdater::class)->failLocally(
            $this->generation,
            'provider_unavailable',
            'Pixelforge was too busy to accept this generation. Please try again in a minute.',
        );
    }

    private function retryDelay(): int
    {
        return min(60, 2 ** $this->attempts());
    }
}
