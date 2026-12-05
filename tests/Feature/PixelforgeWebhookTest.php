<?php

namespace Tests\Feature;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\PixelforgeFixtures;
use Tests\TestCase;

class PixelforgeWebhookTest extends TestCase
{
    use PixelforgeFixtures, RefreshDatabase;

    private const SECRET = 'whsec_test';

    private const HOLD = 467_343_750;

    private const PRICE = 381_887_500;

    private User $user;

    private Generation $generation;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.pixelforge.webhook_secret' => self::SECRET]);

        $this->user = User::factory()->create(['balance' => 0]);
        $this->generation = Generation::factory()->for($this->user)->submitted()->create(['held' => self::HOLD]);
    }

    public function test_a_succeeded_event_charges_the_exact_price(): void
    {
        $this->sendEvent($this->event('evt_1', 'succeeded'))->assertNoContent();

        $this->generation->refresh();
        $this->assertSame(GenerationStatus::Succeeded, $this->generation->status);
        $this->assertSame(self::PRICE, $this->generation->charged);
        $this->assertSame(self::HOLD - self::PRICE, $this->user->fresh()->balance);
    }

    public function test_an_event_delivered_twice_is_recorded_once(): void
    {
        $event = $this->event('evt_1', 'succeeded');

        $this->sendEvent($event)->assertNoContent();
        $this->sendEvent($event)->assertNoContent();

        $this->assertSame(1, DB::table('webhook_events')->count());
        $this->assertSame(self::HOLD - self::PRICE, $this->user->fresh()->balance);
    }

    public function test_the_same_result_in_a_different_event_is_not_charged_twice(): void
    {
        $this->sendEvent($this->event('evt_1', 'succeeded'))->assertNoContent();
        $this->sendEvent($this->event('evt_2', 'succeeded'))->assertNoContent();

        $this->assertSame(self::HOLD - self::PRICE, $this->user->fresh()->balance);
    }

    public function test_a_late_processing_event_does_not_undo_success(): void
    {
        $this->sendEvent($this->event('evt_2', 'succeeded'))->assertNoContent();
        $this->sendEvent($this->event('evt_1', 'processing'))->assertNoContent();

        $this->assertSame(GenerationStatus::Succeeded, $this->generation->fresh()->status);
    }

    public function test_events_can_arrive_before_the_create_call_returns(): void
    {
        $pending = Generation::factory()->for($this->user)->create();

        $this->sendEvent($this->event('evt_1', 'processing', [
            'id' => 'gen_early', 'metadata' => ['generation_key' => $pending->idempotency_key],
        ]))->assertNoContent();

        $pending->refresh();
        $this->assertSame(GenerationStatus::Processing, $pending->status);
        $this->assertSame('gen_early', $pending->pixelforge_id);
    }

    public function test_a_failed_event_is_free(): void
    {
        $this->sendEvent($this->event('evt_1', 'failed', [
            'error' => ['code' => 'internal_error', 'message' => 'Something went wrong on our side.'],
        ]))->assertNoContent();

        $this->assertSame(0, $this->generation->fresh()->charged);
        $this->assertSame(self::HOLD, $this->user->fresh()->balance);
    }

    public function test_an_event_that_fails_to_apply_is_not_marked_as_seen_so_the_retry_works(): void
    {
        // "succeeded" without usage can't be priced, so applying it throws.
        $broken = $this->event('evt_1', 'succeeded', ['usage' => null]);

        $this->sendEvent($broken)->assertServerError();
        $this->assertSame(0, DB::table('webhook_events')->count());
        $this->assertSame(GenerationStatus::Queued, $this->generation->fresh()->status);

        // Pixelforge redelivers the same event id, this time complete.
        $this->sendEvent($this->event('evt_1', 'succeeded'))->assertNoContent();
        $this->assertSame(self::HOLD - self::PRICE, $this->user->fresh()->balance);
    }

    public function test_ping_events_are_acknowledged(): void
    {
        $this->sendEvent(['id' => 'evt_ping', 'object' => 'event', 'type' => 'ping', 'created_at' => now()->toIso8601String(), 'data' => []])
            ->assertNoContent();
    }

    public function test_it_rejects_a_bad_signature(): void
    {
        $this->sendEvent($this->event('evt_1', 'succeeded'), secret: 'whsec_wrong')->assertBadRequest();

        $this->assertUntouched();
    }

    public function test_it_rejects_a_tampered_body(): void
    {
        $body = json_encode($this->event('evt_1', 'succeeded'));
        $timestamp = time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$body}", self::SECRET);

        $this->postRaw(str_replace('3184', '1', $body), "t={$timestamp},v1={$signature}")->assertBadRequest();

        $this->assertUntouched();
    }

    public function test_it_rejects_replayed_old_events(): void
    {
        $this->sendEvent($this->event('evt_1', 'succeeded'), timestamp: time() - 301)->assertBadRequest();

        $this->assertUntouched();
    }

    public function test_it_rejects_everything_when_no_secret_is_configured(): void
    {
        config(['services.pixelforge.webhook_secret' => null]);

        $this->sendEvent($this->event('evt_1', 'succeeded'), secret: '')->assertBadRequest();
    }

    private function event(string $id, string $status, array $overrides = []): array
    {
        return [
            'id' => $id,
            'object' => 'event',
            'type' => "generation.{$status}",
            'created_at' => now()->toIso8601String(),
            'data' => ['object' => self::generationFixture([
                'id' => $this->generation->pixelforge_id,
                'status' => $status,
                'metadata' => ['generation_key' => $this->generation->idempotency_key],
                ...$overrides,
            ])],
        ];
    }

    private function sendEvent(array $event, ?int $timestamp = null, string $secret = self::SECRET): TestResponse
    {
        $body = json_encode($event);
        $timestamp ??= time();

        return $this->postRaw($body, "t={$timestamp},v1=".hash_hmac('sha256', "{$timestamp}.{$body}", $secret));
    }

    private function postRaw(string $body, string $signature): TestResponse
    {
        return $this->call('POST', '/api/webhooks/pixelforge', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_PIXELFORGE_SIGNATURE' => $signature,
        ], content: $body);
    }

    private function assertUntouched(): void
    {
        $this->assertSame(GenerationStatus::Queued, $this->generation->fresh()->status);
        $this->assertSame(0, DB::table('webhook_events')->count());
    }
}
