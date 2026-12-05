<?php

namespace Tests\Feature;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class AdminReportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.admin_emails' => ['ops@example.com']]);
        $this->admin = User::factory()->create(['email' => 'OPS@example.com']);
        $this->travelTo('2026-11-05 12:00:00');
    }

    public function test_only_operators_can_see_the_report(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/report')->assertForbidden();
    }

    public function test_it_reports_spend_cost_and_profit_per_completed_day_and_user(): void
    {
        $alice = User::factory()->create(['name' => 'Alice']);
        $bob = User::factory()->create(['name' => 'Bob']);

        // Created on the 3rd but completed on the 4th: Pixelforge bills it on the 4th.
        $this->succeeded($alice, '2026-11-04 00:00:10', providerCost: 305_510_000, charged: 381_887_500, createdAt: '2026-11-03 23:59:50');
        $this->succeeded($alice, '2026-11-04 10:00:00', providerCost: 100_000_000, charged: 125_000_000);
        $this->succeeded($bob, '2026-11-04 23:59:59', providerCost: 1, charged: 2);
        $this->succeeded($bob, '2026-11-05 09:00:00', providerCost: 4_000_000, charged: 5_000_000);
        Generation::factory()->for($bob)->submitted(GenerationStatus::Failed)->create(['completed_at' => '2026-11-05 09:00:00', 'charged' => 0, 'provider_cost' => 0]);

        Http::fake(['*/v1/usage*' => Http::response(['object' => 'usage', 'data' => [
            ['date' => '2026-11-04', 'generations' => 3, 'cost_usd' => '0.405510001'],
            ['date' => '2026-11-05', 'generations' => 1, 'cost_usd' => '0.003000000'], // Pixelforge disagrees
        ]])]);

        $this->actingAs($this->admin)
            ->get('/admin/report?from=2026-11-04&to=2026-11-05')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/Report')
                ->where('days.0.date', '2026-11-05')
                ->where('days.0.matches_pixelforge', false)
                ->where('days.0.difference', '-0.001') // Pixelforge $0.003 vs our $0.004
                ->where('days.1.difference', null)
                ->where('unfinished', 0)
                ->where('days.1.date', '2026-11-04')
                ->where('days.1.generations', 3)
                ->where('days.1.charged', '0.506887502')
                ->where('days.1.provider_cost', '0.405510001')
                ->where('days.1.profit', '0.101377501')
                ->where('days.1.pixelforge_cost', '0.405510001')
                ->where('days.1.matches_pixelforge', true)
                ->where('days.1.users.0.name', 'Alice')
                ->where('days.1.users.0.generations', 2)
                ->where('days.1.users.0.charged', '0.5068875')
                ->where('days.1.users.1.name', 'Bob')
                ->where('totals.generations', 4)
                ->where('totals.provider_cost', '0.409510001')
                ->where('totals.pixelforge_cost', '0.408510001')
                ->where('totals.matches_pixelforge', false));

        Http::assertSent(fn (Request $request) => $request['start_date'] === '2026-11-04' && $request['end_date'] === '2026-11-05');
    }

    public function test_generations_of_deleted_users_stay_in_the_report(): void
    {
        $user = User::factory()->create();
        $this->succeeded($user, '2026-11-04 10:00:00', providerCost: 100, charged: 125);
        Http::fake(['*/v1/usage*' => Http::response(['object' => 'usage', 'data' => [
            ['date' => '2026-11-04', 'generations' => 1, 'cost_usd' => '0.000000100'],
        ]])]);

        $user->delete();

        $this->actingAs($this->admin)
            ->get('/admin/report?from=2026-11-04&to=2026-11-05')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('days.0.users.0.name', 'Deleted user')
                ->where('days.0.matches_pixelforge', true));
    }

    public function test_it_defaults_to_the_last_30_days(): void
    {
        Http::fake(['*/v1/usage*' => Http::response(['object' => 'usage', 'data' => []])]);

        $this->actingAs($this->admin)
            ->get('/admin/report')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters', ['from' => '2026-10-07', 'to' => '2026-11-05']));
    }

    public function test_it_still_reports_when_pixelforge_usage_is_unavailable(): void
    {
        $this->succeeded(User::factory()->create(), '2026-11-04 10:00:00', providerCost: 100, charged: 125);
        Http::fake(['*/v1/usage*' => Http::response(status: 503)]);

        $this->actingAs($this->admin)
            ->get('/admin/report?from=2026-11-04&to=2026-11-05')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('days.0.provider_cost', '0.0000001')
                ->where('days.0.pixelforge_cost', null)
                ->whereType('usageError', 'string'));
    }

    public function test_it_limits_the_range_to_what_pixelforge_supports(): void
    {
        $this->actingAs($this->admin)
            ->get('/admin/report?from=2026-01-01&to=2026-11-05')
            ->assertSessionHasErrors('from');
    }

    private function succeeded(User $user, string $completedAt, int $providerCost, int $charged, ?string $createdAt = null): void
    {
        Generation::factory()->for($user)->submitted(GenerationStatus::Succeeded)->create([
            'completed_at' => $completedAt,
            'provider_cost' => $providerCost,
            'charged' => $charged,
            'held' => 0,
            'created_at' => $createdAt ?? $completedAt,
        ]);
    }
}
