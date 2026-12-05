<?php

namespace App\Services\Pixelforge;

use Illuminate\Http\Client\HttpClientException;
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

    /**
     * Current published rates, cached briefly because they rarely change.
     *
     * If Pixelforge can't be reached, the last rates we saw are used instead: quotes only
     * size the hold, and the final charge always uses the rates stored on the generation.
     */
    public function pricing(): Pricing
    {
        try {
            $pricing = Cache::remember('pixelforge.pricing', now()->addMinutes(10), function () {
                $pricing = $this->http()->get('pricing')->throw()->json();
                Cache::forever('pixelforge.pricing.last_known', $pricing);

                return $pricing;
            });
        } catch (HttpClientException $e) {
            $pricing = Cache::get('pixelforge.pricing.last_known') ?? throw $e;
            report($e);
        }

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
