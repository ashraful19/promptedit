<?php

namespace App\Http\Controllers;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Spend, provider cost and profit per UTC day and user, checked against Pixelforge's own records.
 */
class AdminReportController extends Controller
{
    /** GET /v1/usage accepts at most 92 days. */
    private const MAX_DAYS = 92;

    public function __invoke(Request $request, PixelforgeClient $pixelforge): Response
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $to = CarbonImmutable::parse($data['to'] ?? 'today', 'UTC')->startOfDay();
        $from = CarbonImmutable::parse($data['from'] ?? $to->subDays(29)->toDateString(), 'UTC')->startOfDay();

        if ($from->diffInDays($to) >= self::MAX_DAYS) {
            throw ValidationException::withMessages(['from' => 'Choose a range of at most '.self::MAX_DAYS.' days.']);
        }

        // Pixelforge bills a generation on the UTC day it completed, so we group the same way.
        $rows = Generation::query()
            ->with('user:id,name,email')
            ->where('status', GenerationStatus::Succeeded)
            ->where('completed_at', '>=', $from)
            ->where('completed_at', '<', $to->addDay())
            ->selectRaw('DATE(completed_at) AS day, user_id, COUNT(*) AS generations, SUM(charged) AS charged, SUM(provider_cost) AS provider_cost')
            ->groupBy('day', 'user_id')
            ->get();

        [$pixelforgeCosts, $usageError] = $this->pixelforgeCosts($pixelforge, $from, $to);

        $days = $rows->pluck('day')
            ->merge(array_keys(array_filter($pixelforgeCosts)))
            ->unique()
            ->sortDesc()
            ->map(function (string $day) use ($rows, $pixelforgeCosts, $usageError) {
                $dayRows = $rows->where('day', $day);

                return [
                    'date' => $day,
                    ...$this->totals($dayRows, $usageError ? null : ($pixelforgeCosts[$day] ?? 0)),
                    'users' => $dayRows->sortByDesc('charged')->map(fn ($row) => [
                        'user_id' => $row->user_id,
                        'name' => $row->user?->name ?? 'Deleted user',
                        'email' => $row->user?->email,
                        ...$this->totals(collect([$row])),
                    ])->values(),
                ];
            })
            ->values();

        return Inertia::render('Admin/Report', [
            'filters' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'days' => $days,
            'totals' => $this->totals($rows, $usageError ? null : array_sum($pixelforgeCosts)),
            'usageError' => $usageError,
            // Results we are still waiting for are a common, temporary reason for a mismatch.
            'unfinished' => Generation::whereNotIn('status', [GenerationStatus::Succeeded, GenerationStatus::Failed])->count(),
        ]);
    }

    /** @return array{0: array<string, int>, 1: ?string} Nanodollars per day, or an error message. */
    private function pixelforgeCosts(PixelforgeClient $pixelforge, CarbonImmutable $from, CarbonImmutable $to): array
    {
        try {
            $usage = $pixelforge->usage($from->toDateString(), $to->toDateString());
        } catch (HttpClientException $e) {
            report($e);

            return [[], 'Could not load usage from Pixelforge, so provider costs are not compared.'];
        }

        return [collect($usage['data'])->mapWithKeys(fn (array $day) => [$day['date'] => Money::toNanos($day['cost_usd'])])->all(), null];
    }

    private function totals(Collection $rows, ?int $pixelforgeCost = null): array
    {
        $charged = (int) $rows->sum('charged');
        $providerCost = (int) $rows->sum('provider_cost');

        return [
            'generations' => (int) $rows->sum('generations'),
            'charged' => Money::format($charged),
            'provider_cost' => Money::format($providerCost),
            'profit' => Money::format($charged - $providerCost),
            'pixelforge_cost' => $pixelforgeCost === null ? null : Money::format($pixelforgeCost),
            'matches_pixelforge' => $pixelforgeCost === null ? null : $pixelforgeCost === $providerCost,
            'difference' => $pixelforgeCost === null || $pixelforgeCost === $providerCost ? null : Money::format($pixelforgeCost - $providerCost),
        ];
    }
}
