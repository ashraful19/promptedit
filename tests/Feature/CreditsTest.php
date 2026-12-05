<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreditsTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_can_buy_a_credit_pack(): void
    {
        $user = User::factory()->create(['balance' => 1]);

        $this->actingAs($user)
            ->from('/generate')
            ->post('/credits', ['amount' => 10])
            ->assertRedirect('/generate')
            ->assertSessionHas('success');

        $this->assertSame(10_000_000_001, $user->fresh()->balance);
    }

    public function test_only_the_offered_packs_can_be_bought(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/credits', ['amount' => 1_000_000])->assertSessionHasErrors('amount');
        $this->actingAs($user)->post('/credits', ['amount' => -5])->assertSessionHasErrors('amount');

        $this->assertSame(0, $user->fresh()->balance);
    }

    public function test_the_balance_is_shared_with_every_page(): void
    {
        $this->actingAs(User::factory()->create(['balance' => 2_500_000_000]))
            ->get('/generate')
            ->assertInertia(fn ($page) => $page->where('auth.balance', '2.50'));
    }
}
