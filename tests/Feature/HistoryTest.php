<?php

namespace Tests\Feature;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class HistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_see_only_their_own_generations_newest_first(): void
    {
        $user = User::factory()->create();
        $older = Generation::factory()->for($user)->create(['prompt' => 'Older']);
        $newer = Generation::factory()->for($user)->create(['prompt' => 'Newer']);
        Generation::factory()->create(['prompt' => 'Someone else']);

        $this->actingAs($user)
            ->get('/generations')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Generations/Index')
                ->has('generations.data', 2)
                ->where('generations.data.0.id', $newer->id)
                ->where('generations.data.1.id', $older->id));
    }

    public function test_it_shows_status_and_exact_costs(): void
    {
        $user = User::factory()->create();
        Generation::factory()->for($user)->submitted(GenerationStatus::Succeeded)->create([
            'estimated_cost' => 300_000_000,
            'max_cost' => 467_343_750,
            'charged' => 381_887_500,
            'image_url' => 'https://pixelforge.promptedit.dev/images/x.png',
            'image_url_expires_at' => now()->addDay(),
        ]);

        $this->actingAs($user)
            ->get('/generations')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('generations.data.0.status', 'succeeded')
                ->where('generations.data.0.estimated_cost', '0.30')
                ->where('generations.data.0.max_cost', '0.46734375')
                ->where('generations.data.0.charged', '0.3818875')
                ->where('generations.data.0.image_url', 'https://pixelforge.promptedit.dev/images/x.png')
                ->where('generations.data.0.image_expired', false));
    }

    public function test_it_says_when_a_generation_is_waiting_for_capacity(): void
    {
        $user = User::factory()->create();
        Generation::factory()->for($user)->create(['error_code' => 'concurrency_limit_exceeded']);

        $this->actingAs($user)
            ->get('/generations')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('generations.data.0.status', 'pending')
                ->where('generations.data.0.retrying', true));
    }

    public function test_expired_image_links_are_not_sent_to_the_browser(): void
    {
        $user = User::factory()->create();
        Generation::factory()->for($user)->submitted(GenerationStatus::Succeeded)->create([
            'image_url' => 'https://pixelforge.promptedit.dev/images/x.png',
            'image_url_expires_at' => now()->subMinute(),
        ]);

        $this->actingAs($user)
            ->get('/generations')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('generations.data.0.image_url', null)
                ->where('generations.data.0.image_expired', true));
    }
}
