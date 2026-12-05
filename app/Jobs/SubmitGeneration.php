<?php

namespace App\Jobs;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Services\Pixelforge\GenerationUpdater;
use App\Services\Pixelforge\PixelforgeClient;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends a generation to Pixelforge, waiting out rate limits, concurrency limits and overloads.
 *
 * Every attempt reuses the generation's Idempotency-Key, so a retry after a timeout
 * can never create (or bill) a second generation.
 */
class SubmitGeneration implements ShouldQueue
{
    use Queueable;

    /** Waiting for one of the 3 concurrency slots is normal, so allow time for slow generations ahead of us. */
    public const RETRY_FOR_MINUTES = 15;

    /** Shown to users, so they name "the image service" rather than our supplier. */
    private const MESSAGES = [
        'content_policy_violation' => 'The image service rejected this prompt under its content policy. Try rewording it.',
        'daily_limit_exceeded' => 'We have reached today\'s generation limit. Please try again tomorrow (UTC).',
        'invalid_api_key' => 'Image generation is misconfigured on our side. Please try again later.',
    ];

    public function __construct(public Generation $generation) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(self::RETRY_FOR_MINUTES);
    }

    public function handle(PixelforgeClient $pixelforge, GenerationUpdater $updater): void
    {
        if ($this->generation->refresh()->status !== GenerationStatus::Pending) {
            return; // Already accepted: Pixelforge's webhook can arrive before our create call returns.
        }

        try {
            $response = $pixelforge->createGeneration($this->generation->toPixelforgeRequest(), $this->generation->idempotency_key);
        } catch (ConnectionException) {
            $this->retryLater('connection_error', $this->retryDelay());

            return;
        }

        if ($response->successful()) {
            $updater->applyRemote($response->json());

            return;
        }

        $code = $response->json('error.code');

        // Rate limits, concurrency limits and overloads are temporary. The daily quota is not.
        if ($response->serverError() || ($response->status() === 429 && $code !== 'daily_limit_exceeded')) {
            $this->retryLater($code ?? "http_{$response->status()}", max((int) $response->header('Retry-After'), $this->retryDelay()));

            return;
        }

        if ($code === 'invalid_api_key') {
            Log::critical('Pixelforge rejected our API key.');
        }

        $updater->failLocally(
            $this->generation,
            $code ?? "http_{$response->status()}",
            self::MESSAGES[$code] ?? $response->json('error.message') ?? 'The image service rejected the request.',
        );
    }

    /** Runs once the retry window has passed. */
    public function failed(?Throwable $exception): void
    {
        app(GenerationUpdater::class)->failLocally(
            $this->generation,
            'provider_unavailable',
            'The image service stayed too busy to accept this generation. Please try again.',
        );
    }

    /** Remember why we are waiting, so the history can say so instead of looking stuck. */
    private function retryLater(string $reason, int $seconds): void
    {
        $this->generation->update(['error_code' => $reason]);
        $this->release($seconds);
    }

    /** Exponential backoff with jitter, so jobs waiting for the same slot don't all retry at once. */
    private function retryDelay(): int
    {
        return min(60, 2 ** $this->attempts()) + random_int(0, 3);
    }
}
