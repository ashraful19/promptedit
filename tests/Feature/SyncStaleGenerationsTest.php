<?php

namespace Tests\Feature;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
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
            'metadata' => ['generation_id' => (string) $stale->id],
        ]))]);

        $this->artisan('generations:sync')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), $stale->pixelforge_id));
        $this->assertSame(GenerationStatus::Succeeded, $stale->fresh()->status);
        $this->assertSame(467_343_750 - 381_887_500, $user->fresh()->balance);
        $this->assertSame(GenerationStatus::Queued, $recent->fresh()->status);
        $this->assertSame(GenerationStatus::Succeeded, $finished->fresh()->status);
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
                'metadata' => ['generation_id' => (string) $second->id],
            ])),
        ]);

        $this->artisan('generations:sync')->assertSuccessful();

        $this->assertSame(GenerationStatus::Queued, $first->fresh()->status);
        $this->assertSame(GenerationStatus::Processing, $second->fresh()->status);
    }
}
