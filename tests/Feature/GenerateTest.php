<?php

namespace Tests\Feature;

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\PixelforgeFixtures;
use Tests\TestCase;

class GenerateTest extends TestCase
{
    use PixelforgeFixtures, RefreshDatabase;

    private const DOLLAR = 1_000_000_000;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    private function fakePricing(): void
    {
        Http::fake(['*/v1/pricing' => Http::response(self::pricingFixture())]);
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get('/generate')->assertRedirect('/login');
    }

    public function test_the_generate_page_renders(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/generate')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Generations/Create')
                ->where('sizes', Generation::SIZES)
                ->where('qualities', Generation::QUALITIES));
    }

    public function test_try_again_prefills_the_form_from_one_of_the_users_own_generations(): void
    {
        $user = User::factory()->create();
        $mine = Generation::factory()->for($user)->create(['prompt' => 'Mine', 'quality' => 'high']);
        $theirs = Generation::factory()->create(['prompt' => 'Theirs']);

        $this->actingAs($user)
            ->get("/generate?from={$mine->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('prefill.prompt', 'Mine')
                ->where('prefill.quality', 'high'));

        $this->actingAs($user)
            ->get("/generate?from={$theirs->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('prefill', null));
    }

    public function test_an_empty_or_blank_prompt_is_rejected_without_holding_credits(): void
    {
        $user = User::factory()->create(['balance' => self::DOLLAR]);

        foreach (['', '   '] as $prompt) {
            $this->actingAs($user)->post('/generations', [
                'prompt' => $prompt,
                'size' => '1024x1024',
                'quality' => 'low',
            ])->assertSessionHasErrors('prompt');
        }

        $this->assertSame(0, Generation::count());
        $this->assertSame(self::DOLLAR, $user->fresh()->balance);
        Queue::assertNothingPushed();
    }

    public function test_blank_reference_image_inputs_are_ignored(): void
    {
        $this->fakePricing();
        $user = User::factory()->create(['balance' => self::DOLLAR]);

        $this->actingAs($user)->post('/generations', [
            'prompt' => 'A cat',
            'size' => '1024x1024',
            'quality' => 'low',
            'reference_images' => ['', 'https://example.com/a.png', '  '],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['https://example.com/a.png'], Generation::sole()->reference_images);
    }

    public function test_reference_image_errors_point_at_the_right_input(): void
    {
        $this->actingAs(User::factory()->create(['balance' => self::DOLLAR]))
            ->post('/generations', [
                'prompt' => 'A cat', 'size' => '1024x1024', 'quality' => 'low',
                'reference_images' => ['', 'not a url'],
            ])
            ->assertSessionHasErrors('reference_images.1')
            ->assertSessionDoesntHaveErrors('reference_images.0');
    }

    public function test_it_quotes_the_price_before_submitting(): void
    {
        $this->fakePricing();
        $user = User::factory()->create(['balance' => self::DOLLAR]);

        // The docs' worked example: at most $0.373875 from Pixelforge, $0.46734375 with our 25%.
        $this->actingAs($user)
            ->getJson('/generations/estimate?characters=400&size=1536x1024&quality=high&reference_images=2')
            ->assertOk()
            ->assertJson(['max' => '0.46734375', 'affordable' => true])
            ->assertJsonStructure(['estimate']);
    }

    public function test_the_quote_says_when_the_user_cannot_afford_it(): void
    {
        $this->fakePricing();
        $this->actingAs(User::factory()->create(['balance' => 0]))
            ->getJson('/generations/estimate?characters=10&size=1024x1024&quality=low&reference_images=0')
            ->assertOk()
            ->assertJson(['affordable' => false]);
    }

    public function test_submitting_holds_the_maximum_price_and_queues_the_generation(): void
    {
        $this->fakePricing();
        $user = User::factory()->create(['balance' => self::DOLLAR]);

        $this->actingAs($user)->post('/generations', [
            'prompt' => str_repeat('a', 400),
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => ['https://example.com/a.png', 'https://example.com/b.png'],
        ])->assertRedirect('/generations')->assertSessionHasNoErrors();

        $generation = Generation::sole();
        $this->assertSame(GenerationStatus::Pending, $generation->status);
        $this->assertSame(467_343_750, $generation->max_cost);
        $this->assertSame(467_343_750, $generation->held);
        $this->assertLessThan($generation->max_cost, $generation->estimated_cost);
        $this->assertSame(self::DOLLAR - 467_343_750, $user->fresh()->balance);

        Queue::assertPushed(SubmitGeneration::class, fn ($job) => $job->generation->is($generation));
    }

    public function test_it_refuses_to_start_a_generation_the_user_cannot_afford(): void
    {
        $this->fakePricing();
        $user = User::factory()->create(['balance' => 1000]);

        $this->actingAs($user)
            ->post('/generations', ['prompt' => 'A cat', 'size' => '1024x1024', 'quality' => 'low'])
            ->assertSessionHasErrors('credits');

        $this->assertSame(0, Generation::count());
        $this->assertSame(1000, $user->fresh()->balance);
        Queue::assertNothingPushed();
    }

    public function test_it_validates_against_pixelforges_limits(): void
    {
        $this->actingAs(User::factory()->create(['balance' => self::DOLLAR]))
            ->post('/generations', [
                'prompt' => str_repeat('a', 4001),
                'size' => '512x512',
                'quality' => 'ultra',
                'reference_images' => ['ftp://example.com/a.png', 'b', 'c', 'd', 'e'],
            ])
            ->assertSessionHasErrors(['prompt', 'size', 'quality', 'reference_images', 'reference_images.0']);

        $this->assertSame(0, Generation::count());
    }

    public function test_it_quotes_with_the_last_known_prices_when_pixelforge_pricing_is_down(): void
    {
        Http::fakeSequence('*/v1/pricing')
            ->push(self::pricingFixture())
            ->pushStatus(503);
        $user = User::factory()->create(['balance' => self::DOLLAR]);
        $url = '/generations/estimate?characters=400&size=1536x1024&quality=high&reference_images=2';

        $this->actingAs($user)->getJson($url)->assertOk();
        cache()->forget('pixelforge.pricing'); // the short-lived cache expires

        $this->actingAs($user)->getJson($url)->assertOk()->assertJson(['max' => '0.46734375']);
    }

    public function test_it_explains_when_pricing_is_unavailable(): void
    {
        Http::fake(['*/v1/pricing' => Http::response(status: 503)]);

        $this->actingAs(User::factory()->create(['balance' => self::DOLLAR]))
            ->getJson('/generations/estimate?characters=10&size=1024x1024&quality=low&reference_images=0')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pricing');
    }
}
