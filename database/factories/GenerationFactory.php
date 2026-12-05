<?php

namespace Database\Factories;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Generation>
 */
class GenerationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => GenerationStatus::Pending,
            'prompt' => fake()->sentence(),
            'size' => '1024x1024',
            'quality' => 'medium',
            'reference_images' => [],
            'estimated_cost' => 100_000_000,
            'max_cost' => 150_000_000,
            'held' => 150_000_000,
        ];
    }

    /** Accepted by Pixelforge and waiting for its result. */
    public function submitted(GenerationStatus $status = GenerationStatus::Queued): static
    {
        return $this->state(fn () => [
            'status' => $status,
            'pixelforge_id' => 'gen_'.Str::ulid(),
        ]);
    }
}
