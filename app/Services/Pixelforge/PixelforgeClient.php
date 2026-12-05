<?php

namespace App\Services\Pixelforge;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class PixelforgeClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
    ) {}

    /** Current published rates. Cached briefly: they rarely change and each call counts against the rate limit. */
    public function pricing(): Pricing
    {
        $pricing = Cache::remember('pixelforge.pricing', now()->addMinutes(10), fn () => $this->http()->get('pricing')->throw()->json());

        return new Pricing($pricing);
    }

    /** Returns the raw response: callers need the status and error code to decide whether to retry. */
    public function createGeneration(array $parameters, string $idempotencyKey): Response
    {
        return $this->http()
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->post('generations', $parameters);
    }

    public function generation(string $id): array
    {
        return $this->http()->get("generations/{$id}")->throw()->json();
    }

    /** What Pixelforge billed this API key per UTC day (dates are inclusive, Y-m-d). */
    public function usage(string $startDate, string $endDate): array
    {
        return $this->http()
            ->get('usage', ['start_date' => $startDate, 'end_date' => $endDate])
            ->throw()
            ->json();
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withToken($this->apiKey)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(15);
    }
}
