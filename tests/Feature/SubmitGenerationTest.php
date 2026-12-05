<?php

namespace Tests\Feature;

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\User;
use App\Services\Pixelforge\GenerationUpdater;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\PixelforgeFixtures;
use Tests\TestCase;

class SubmitGenerationTest extends TestCase
{
    use PixelforgeFixtures, RefreshDatabase;

    private User $user;

    private Generation $generation;

    protected function setUp(): void
    {
        parent::setUp();

        // The user had 1,000 nanodollars left after the 150,000,000 hold.
        $this->user = User::factory()->create(['balance' => 1000]);
        $this->generation = Generation::factory()->for($this->user)->create([
            'prompt' => 'A lighthouse',
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => ['https://example.com/style.png'],
        ]);
    }

    public function test_it_sends_the_generation_with_an_idempotency_key_and_records_the_pixelforge_id(): void
    {
        Http::fake(['*/v1/generations' => Http::response(self::generationFixture([
            'id' => 'gen_abc',
            'status' => 'queued',
            'metadata' => ['generation_key' => $this->generation->idempotency_key],
            'usage' => null,
            'image_url' => null,
        ]), 202)]);

        $this->runJob();

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->header('Idempotency-Key')[0] === $this->generation->idempotency_key
            && $request->data() === [
                'prompt' => 'A lighthouse',
                'size' => '1536x1024',
                'quality' => 'high',
                'reference_images' => ['https://example.com/style.png'],
                'metadata' => ['generation_key' => $this->generation->idempotency_key],
            ]);

        $this->generation->refresh();
        $this->assertSame('gen_abc', $this->generation->pixelforge_id);
        $this->assertSame(GenerationStatus::Queued, $this->generation->status);
    }

    public function test_it_does_not_send_unknown_or_empty_parameters(): void
    {
        $this->generation->update(['reference_images' => []]);
        Http::fake(['*/v1/generations' => Http::response(self::generationFixture([
            'status' => 'queued', 'metadata' => ['generation_key' => $this->generation->idempotency_key],
        ]), 202)]);

        $this->runJob();

        Http::assertSent(fn (Request $request) => ! array_key_exists('reference_images', $request->data()));
    }

    public function test_it_waits_out_overloads_using_retry_after(): void
    {
        Http::fake(['*/v1/generations' => Http::response(
            ['error' => ['type' => 'api_error', 'code' => 'overloaded', 'message' => 'Overloaded.']], 503, ['Retry-After' => '2'],
        )]);

        $job = $this->runJob();

        $job->assertReleased();
        $this->assertContains($job->job->releaseDelay, range(2, 5)); // Retry-After or backoff, plus jitter
        $this->assertSame(GenerationStatus::Pending, $this->generation->fresh()->status);
        $this->assertSame('overloaded', $this->generation->fresh()->error_code, 'the history can say why it is waiting');
    }

    public function test_it_waits_for_a_concurrency_slot(): void
    {
        Http::fake(['*/v1/generations' => Http::response(
            ['error' => ['type' => 'rate_limit_error', 'code' => 'concurrency_limit_exceeded', 'message' => 'Too many.']], 429, ['Retry-After' => '5'],
        )]);

        $this->runJob()->assertReleased(delay: 5);
    }

    public function test_it_retries_after_network_errors(): void
    {
        Http::fake(['*/v1/generations' => Http::failedConnection()]);

        $this->runJob()->assertReleased();
    }

    public function test_a_rejected_prompt_fails_for_free_and_returns_the_held_credits(): void
    {
        Http::fake(['*/v1/generations' => Http::response(
            ['error' => ['type' => 'invalid_request_error', 'code' => 'content_policy_violation', 'message' => 'Rejected.']], 400,
        )]);

        $this->runJob()->assertNotReleased();

        $this->generation->refresh();
        $this->assertSame(GenerationStatus::Failed, $this->generation->status);
        $this->assertSame('content_policy_violation', $this->generation->error_code);
        $this->assertSame(0, $this->generation->charged);
        $this->assertSame(0, $this->generation->held);
        $this->assertSame(1000 + 150_000_000, $this->user->fresh()->balance);
    }

    public function test_the_daily_limit_is_not_retried(): void
    {
        Http::fake(['*/v1/generations' => Http::response(
            ['error' => ['type' => 'rate_limit_error', 'code' => 'daily_limit_exceeded', 'message' => 'Daily limit.']], 429,
        )]);

        $this->runJob()->assertNotReleased();

        $this->assertSame('daily_limit_exceeded', $this->generation->fresh()->error_code);
    }

    public function test_it_keeps_retrying_for_long_enough_to_get_a_concurrency_slot(): void
    {
        $this->freezeTime();

        $this->assertEquals(now()->addMinutes(15), (new SubmitGeneration($this->generation))->retryUntil());
    }

    public function test_an_invalid_api_key_fails_for_free_without_retrying(): void
    {
        Http::fake(['*/v1/generations' => Http::response(
            ['error' => ['type' => 'authentication_error', 'code' => 'invalid_api_key', 'message' => 'Invalid key.']], 401,
        )]);

        $this->runJob()->assertNotReleased();

        $this->assertSame('invalid_api_key', $this->generation->fresh()->error_code);
        $this->assertSame(1000 + 150_000_000, $this->user->fresh()->balance);
    }

    public function test_giving_up_fails_the_generation_for_free(): void
    {
        (new SubmitGeneration($this->generation))->failed(null);

        $this->generation->refresh();
        $this->assertSame(GenerationStatus::Failed, $this->generation->status);
        $this->assertSame('provider_unavailable', $this->generation->error_code);
        $this->assertSame(1000 + 150_000_000, $this->user->fresh()->balance);
    }

    public function test_it_does_nothing_once_pixelforge_has_accepted_the_generation(): void
    {
        // e.g. the webhook arrived before our create call returned, then the job was retried.
        $this->generation->update(['status' => GenerationStatus::Processing, 'pixelforge_id' => 'gen_abc']);

        $this->runJob();

        Http::assertNothingSent();
    }

    public function test_the_job_can_be_pushed_onto_a_real_queue(): void
    {
        // Building the queue payload calls job methods such as backoff(); a fake queue never does.
        config(['queue.default' => 'database']);

        SubmitGeneration::dispatch($this->generation);

        $this->assertDatabaseCount('jobs', 1);
    }

    private function runJob(): SubmitGeneration
    {
        $job = (new SubmitGeneration($this->generation))->withFakeQueueInteractions();
        $job->handle(app(PixelforgeClient::class), app(GenerationUpdater::class));

        return $job;
    }
}
