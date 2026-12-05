<?php

namespace App\Services\Pixelforge;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The only place that moves generations between statuses and settles their credits.
 *
 * Every change happens in a transaction with the generation row locked, so a webhook,
 * a poll and the create response racing each other can only charge a generation once.
 */
class GenerationUpdater
{
    /**
     * Apply a generation object from Pixelforge (create response, webhook or poll).
     * Safe to call any number of times, in any order.
     */
    public function applyRemote(array $remote): void
    {
        $key = $remote['metadata']['generation_key'] ?? null;
        $status = GenerationStatus::tryFrom($remote['status'] ?? '');

        if (! is_string($key) || ! Str::isUuid($key) || $status === null) {
            Log::warning('Ignoring a Pixelforge generation we cannot match.', ['pixelforge_id' => $remote['id'] ?? null]);

            return;
        }

        DB::transaction(function () use ($remote, $key, $status) {
            $generation = Generation::where('idempotency_key', $key)->lockForUpdate()->first();

            if ($generation === null || ($generation->pixelforge_id !== null && $generation->pixelforge_id !== $remote['id'])) {
                Log::warning('Ignoring a Pixelforge generation that is not ours.', ['pixelforge_id' => $remote['id'] ?? null, 'generation_key' => $key]);

                return;
            }

            $advances = $generation->canAdvanceTo($status);
            $generation->pixelforge_id ??= $remote['id'];

            if ($advances) {
                $generation->status = $status;

                match ($status) {
                    GenerationStatus::Succeeded => $this->succeed($generation, $remote),
                    GenerationStatus::Failed => $this->fail($generation, $remote['error']['code'] ?? 'generation_failed', $remote['error']['message'] ?? 'The generation failed.', Carbon::parse($remote['completed_at'] ?? 'now')),
                    // Not finished yet: clear anything left from a local failure we are recovering from.
                    default => $generation->fill([
                        'error_code' => null, 'error_message' => null, 'charged' => null, 'provider_cost' => null, 'completed_at' => null,
                    ]),
                };
            }

            $generation->save();
        });
    }

    /** Fail a generation Pixelforge never accepted (rejected, or we gave up retrying). Never charged. */
    public function failLocally(Generation $generation, string $code, string $message): void
    {
        DB::transaction(function () use ($generation, $code, $message) {
            $generation = Generation::lockForUpdate()->findOrFail($generation->id);

            if ($generation->status !== GenerationStatus::Pending) {
                return; // Pixelforge accepted it after all; its events decide the outcome.
            }

            $generation->status = GenerationStatus::Failed;
            $this->fail($generation, $code, $message, now());
            $generation->save();
        });
    }

    private function succeed(Generation $generation, array $remote): void
    {
        $providerCost = Pricing::providerCost($remote['usage'], $remote['rates']);

        $generation->fill([
            'usage' => $remote['usage'],
            'rates' => $remote['rates'],
            'provider_cost' => $providerCost,
            'image_url' => $remote['image_url'],
            'image_url_expires_at' => Carbon::parse($remote['image_url_expires_at']),
            'completed_at' => Carbon::parse($remote['completed_at']),
            'error_code' => null,
            'error_message' => null,
        ]);

        $this->settle($generation, Pricing::userPrice($providerCost));
    }

    private function fail(Generation $generation, string $code, string $message, Carbon $completedAt): void
    {
        $generation->fill([
            'provider_cost' => 0,
            'error_code' => $code,
            'error_message' => $message,
            'completed_at' => $completedAt,
        ]);

        $this->settle($generation, 0);
    }

    /** Charge the final price: return the held credits and take the real price instead. */
    private function settle(Generation $generation, int $price): void
    {
        $generation->charged = $price;

        if ($generation->user_id !== null) {
            User::whereKey($generation->user_id)->increment('balance', $generation->held - $price);
        }

        $generation->held = 0;
    }
}
