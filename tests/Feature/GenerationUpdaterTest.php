<?php

namespace Tests\Feature;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use App\Services\Pixelforge\GenerationUpdater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\PixelforgeFixtures;
use Tests\TestCase;

class GenerationUpdaterTest extends TestCase
{
    use PixelforgeFixtures, RefreshDatabase;

    private const HOLD = 467_343_750;

    private const PRICE = 381_887_500; // the docs' example: $0.305510 from Pixelforge + 25%

    private User $user;

    private Generation $generation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['balance' => 0]);
        $this->generation = Generation::factory()->for($this->user)->submitted()->create(['max_cost' => self::HOLD, 'held' => self::HOLD]);
    }

    public function test_success_charges_the_exact_price_and_refunds_the_rest_of_the_hold(): void
    {
        $this->apply($this->remote('succeeded'));

        $this->generation->refresh();
        $this->assertSame(GenerationStatus::Succeeded, $this->generation->status);
        $this->assertSame(305_510_000, $this->generation->provider_cost);
        $this->assertSame(self::PRICE, $this->generation->charged);
        $this->assertSame(0, $this->generation->held);
        $this->assertSame('2026-11-04 14:03:29', $this->generation->completed_at->toDateTimeString());
        $this->assertSame(self::HOLD - self::PRICE, $this->user->fresh()->balance);
    }

    public function test_applying_the_same_result_again_never_charges_twice(): void
    {
        $this->apply($this->remote('succeeded'));
        $this->apply($this->remote('succeeded'));
        $this->apply($this->remote('failed'));

        $this->assertSame(self::PRICE, $this->generation->fresh()->charged);
        $this->assertSame(self::HOLD - self::PRICE, $this->user->fresh()->balance);
    }

    public function test_late_events_never_move_a_generation_backwards(): void
    {
        $this->apply($this->remote('succeeded'));
        $this->apply($this->remote('processing'));
        $this->apply($this->remote('queued'));

        $this->assertSame(GenerationStatus::Succeeded, $this->generation->fresh()->status);
    }

    public function test_failure_is_free_and_returns_the_hold(): void
    {
        $this->apply($this->remote('failed', [
            'error' => ['code' => 'generation_failed', 'message' => 'The model could not produce an image.'],
        ]));

        $this->generation->refresh();
        $this->assertSame(GenerationStatus::Failed, $this->generation->status);
        $this->assertSame(0, $this->generation->charged);
        $this->assertSame(0, $this->generation->provider_cost);
        $this->assertSame('The model could not produce an image.', $this->generation->error_message);
        $this->assertSame(self::HOLD, $this->user->fresh()->balance);
    }

    public function test_it_finds_the_generation_before_knowing_its_pixelforge_id(): void
    {
        $generation = Generation::factory()->for($this->user)->create(['held' => self::HOLD]); // still pending

        $this->apply($this->remote('processing', ['id' => 'gen_new', 'metadata' => ['generation_key' => $generation->idempotency_key]]));

        $generation->refresh();
        $this->assertSame('gen_new', $generation->pixelforge_id);
        $this->assertSame(GenerationStatus::Processing, $generation->status);
    }

    public function test_a_generation_we_gave_up_on_is_still_charged_if_pixelforge_created_it(): void
    {
        $generation = Generation::factory()->for($this->user)->create(['held' => self::HOLD]);
        app(GenerationUpdater::class)->failLocally($generation, 'provider_unavailable', 'Gave up.');
        $this->assertSame(self::HOLD, $this->user->fresh()->balance);

        $this->apply($this->remote('succeeded', ['id' => 'gen_late', 'metadata' => ['generation_key' => $generation->idempotency_key]]));

        $generation->refresh();
        $this->assertSame(GenerationStatus::Succeeded, $generation->status);
        $this->assertSame(self::PRICE, $generation->charged);
        $this->assertSame(self::HOLD - self::PRICE, $this->user->fresh()->balance);
    }

    public function test_recovering_a_local_failure_clears_its_error_until_settled(): void
    {
        $generation = Generation::factory()->for($this->user)->create(['held' => self::HOLD]);
        app(GenerationUpdater::class)->failLocally($generation, 'provider_unavailable', 'Gave up.');

        $this->apply($this->remote('processing', ['id' => 'gen_late', 'metadata' => ['generation_key' => $generation->idempotency_key]]));

        $generation->refresh();
        $this->assertSame(GenerationStatus::Processing, $generation->status);
        $this->assertNull($generation->error_message);
        $this->assertNull($generation->charged);
        $this->assertNull($generation->completed_at);
    }

    public function test_it_ignores_generations_it_cannot_match(): void
    {
        $this->apply($this->remote('succeeded', ['metadata' => []]));
        $this->apply($this->remote('succeeded', ['metadata' => ['generation_key' => '9b2f4c1e-0000-4000-8000-000000000000']]));
        $this->apply($this->remote('succeeded', ['metadata' => ['generation_key' => 'not-a-uuid']]));

        $this->assertSame(GenerationStatus::Queued, $this->generation->fresh()->status);
    }

    public function test_it_ignores_results_for_a_different_pixelforge_generation(): void
    {
        // Same metadata key but another Pixelforge id: never let it overwrite our record.
        $this->apply($this->remote('succeeded', ['id' => 'gen_someone_else']));

        $this->assertSame(GenerationStatus::Queued, $this->generation->fresh()->status);
        $this->assertSame(0, $this->user->fresh()->balance);
    }

    private function remote(string $status, array $overrides = []): array
    {
        return self::generationFixture([
            'id' => $this->generation->pixelforge_id,
            'status' => $status,
            'metadata' => ['generation_key' => $this->generation->idempotency_key],
            ...$overrides,
        ]);
    }

    private function apply(array $remote): void
    {
        app(GenerationUpdater::class)->applyRemote($remote);
    }
}
