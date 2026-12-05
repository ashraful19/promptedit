<?php

namespace App\Http\Controllers;

use App\Services\Pixelforge\GenerationUpdater;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class PixelforgeWebhookController extends Controller
{
    /** Pixelforge signs each attempt with a fresh timestamp; older ones are replays. */
    private const TOLERANCE_SECONDS = 300;

    public function __invoke(Request $request, GenerationUpdater $updater): Response
    {
        abort_unless($this->hasValidSignature($request), 400, 'Invalid Pixelforge signature.');

        $event = json_decode($request->getContent(), true);

        abort_unless(is_string($event['id'] ?? null) && is_string($event['type'] ?? null), 400, 'Malformed event.');

        // Recording the event and applying it share one transaction: if applying fails, the event
        // isn't marked as seen, we answer 500 and Pixelforge's retry gets another chance.
        DB::transaction(function () use ($event, $updater) {
            $isNew = DB::table('webhook_events')->insertOrIgnore([
                'id' => $event['id'],
                'type' => $event['type'],
                'payload' => json_encode($event),
                'received_at' => now(),
            ]) === 1;

            if ($isNew && str_starts_with($event['type'], 'generation.')) {
                $updater->applyRemote($event['data']['object']);
            }
        });

        return response()->noContent();
    }

    /** Header format: "t=<unix timestamp>,v1=<hex HMAC-SHA256 of "<t>.<raw body>">". */
    private function hasValidSignature(Request $request): bool
    {
        $secret = (string) config('services.pixelforge.webhook_secret');
        $parts = [];

        foreach (explode(',', (string) $request->header('Pixelforge-Signature')) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            $parts[$key] = $value;
        }

        $timestamp = $parts['t'] ?? '';

        if ($secret === '' || ! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        // Verify the raw body: re-encoding parsed JSON would not reproduce the signed bytes.
        $expected = hash_hmac('sha256', "{$timestamp}.{$request->getContent()}", $secret);

        return hash_equals($expected, $parts['v1'] ?? '');
    }
}
