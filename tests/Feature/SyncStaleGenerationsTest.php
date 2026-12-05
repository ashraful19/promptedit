<?php

namespace Tests\Feature;

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\PixelforgeFixtures;
use Tests\TestCase;

class SyncStaleGenerationsTest extends TestCase
{
    use PixelforgeFixtures, RefreshDatabase;

    public function test_it_recovers_results_whose_webhooks_were_lost(): void
    {
        $user = User::factory()->create(['balance' => 0]);
        $stale = Generation::factory()->for($user)->submitted(GenerationStatus::Processing)->create([
            'held' => 467_343_750,
            'updated_at' => now()->subMinutes(5),
        ]);
        $recent = Generation::factory()->for($user)->submitted()->create();
        $finished = Generation::factory()->for($user)->submitted(GenerationStatus::Succeeded)->create(['updated_at' => now()->subHour()]);

        Http::fake(["*/v1/generations/{$stale->pixelforge_id}" => Http::response(self::generationFixture([
            'id' => $stale->pixelforge_id,
            'metadata' => ['generation_key' => $stale->idempotency_key],
        ]))]);

        $this->artisan('generations:sync')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), $stale->pixelforge_id));
        $this->assertSame(GenerationStatus::Succeeded, $stale->fresh()->status);
        $this->assertSame(467_343_750 - 381_887_500, $user->fresh()->balance);
        $this->assertSame(GenerationStatus::Queued, $recent->fresh()->status);
        $this->assertSame(GenerationStatus::Succeeded, $finished->fresh()->status);
    }

    public function test_generations_stuck_before_reaching_pixelforge_are_queued_again(): void
    {
        Queue::fake();
        $stuck = Generation::factory()->create(['updated_at' => now()->subMinutes(21)]);
        $stillRetrying = Generation::factory()->create(['updated_at' => now()->subMinutes(14)]);

        $this->artisan('generations:sync')->assertSuccessful();

        Queue::assertPushed(SubmitGeneration::class, 1);
        Queue::assertPushed(SubmitGeneration::class, fn ($job) => $job->generation->is($stuck));
        $this->assertTrue($stuck->fresh()->updated_at->isAfter(now()->subMinute()));
    }

    public function test_one_failing_request_does_not_stop_the_others(): void
    {
        $user = User::factory()->create();
        $first = Generation::factory()->for($user)->submitted()->create(['updated_at' => now()->subMinutes(10)]);
        $second = Generation::factory()->for($user)->submitted()->create(['updated_at' => now()->subMinutes(5)]);

        Http::fake([
            "*/v1/generations/{$first->pixelforge_id}" => Http::response(status: 500),
            "*/v1/generations/{$second->pixelforge_id}" => Http::response(self::generationFixture([
                'id' => $second->pixelforge_id,
                'status' => 'processing',
                'metadata' => ['generation_key' => $second->idempotency_key],
            ])),
        ]);

        $this->artisan('generations:sync')->assertSuccessful();

        $this->assertSame(GenerationStatus::Queued, $first->fresh()->status);
        $this->assertSame(GenerationStatus::Processing, $second->fresh()->status);
    }

    public function test_a_generation_that_cannot_be_applied_does_not_block_the_queue(): void
    {
        $user = User::factory()->create();
        $broken = Generation::factory()->for($user)->submitted()->create(['updated_at' => now()->subMinutes(10)]);
        $healthy = Generation::factory()->for($user)->submitted()->create(['updated_at' => now()->subMinutes(5)]);

        Http::fake([
            // "succeeded" without usage can't be priced, so applying it throws.
            "*/v1/generations/{$broken->pixelforge_id}" => Http::response(self::generationFixture([
                'id' => $broken->pixelforge_id, 'usage' => null, 'metadata' => ['generation_key' => $broken->idempotency_key],
            ])),
            "*/v1/generations/{$healthy->pixelforge_id}" => Http::response(self::generationFixture([
                'id' => $healthy->pixelforge_id, 'status' => 'processing', 'metadata' => ['generation_key' => $healthy->idempotency_key],
            ])),
        ]);

        $this->artisan('generations:sync')->assertSuccessful();

        $this->assertSame(GenerationStatus::Processing, $healthy->fresh()->status);
        $this->assertSame(GenerationStatus::Queued, $broken->fresh()->status);
        $this->assertTrue($broken->fresh()->updated_at->isAfter(now()->subMinute()), 'moved to the back of the queue');
    }

    public function test_it_stops_when_pixelforge_rate_limits_it(): void
    {
        $user = User::factory()->create();
        Generation::factory()->for($user)->submitted()->count(3)->create(['updated_at' => now()->subMinutes(10)]);
        Http::fake(['*/v1/generations/*' => Http::response(['error' => ['code' => 'rate_limit_exceeded']], 429, ['Retry-After' => '30'])]);

        $this->artisan('generations:sync')->assertSuccessful();

        Http::assertSentCount(1);
    }
}
