<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreGenerationRequest;
use App\Http\Resources\GenerationResource;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\User;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\Pricing;
use App\Support\Money;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class GenerationController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Generations/Index', [
            'generations' => GenerationResource::collection(
                $request->user()->generations()->latest('id')->paginate(20),
            ),
        ]);
    }

    public function create(Request $request): Response
    {
        // "Try again" from the history pre-fills the form with one of the user's own generations.
        $previous = $request->filled('from')
            ? $request->user()->generations()->find($request->integer('from'))
            : null;

        return Inertia::render('Generations/Create', [
            'sizes' => Generation::SIZES,
            'qualities' => Generation::QUALITIES,
            'limits' => ['prompt' => Generation::MAX_PROMPT_LENGTH, 'referenceImages' => Generation::MAX_REFERENCE_IMAGES],
            'creditPacks' => CreditController::PACKS,
            'prefill' => $previous?->only(['prompt', 'size', 'quality', 'reference_images']),
        ]);
    }

    /** Live price for the generate form. Takes the prompt's length, not the prompt, to keep the URL short. */
    public function estimate(Request $request, PixelforgeClient $pixelforge): JsonResponse
    {
        $data = $request->validate([
            'characters' => ['required', 'integer', 'min:0', 'max:'.Generation::MAX_PROMPT_LENGTH],
            'size' => ['required', Rule::in(Generation::SIZES)],
            'quality' => ['required', Rule::in(Generation::QUALITIES)],
            'reference_images' => ['required', 'integer', 'min:0', 'max:'.Generation::MAX_REFERENCE_IMAGES],
        ]);

        $quote = $this->pricing($pixelforge)->quote($data['characters'], $data['size'], $data['quality'], $data['reference_images']);

        return response()->json([
            'estimate' => Money::format($quote['estimate']),
            'max' => Money::format($quote['max']),
            'affordable' => $request->user()->balance >= $quote['max'],
        ]);
    }

    public function store(StoreGenerationRequest $request, PixelforgeClient $pixelforge): RedirectResponse
    {
        $data = $request->validated();
        $data['reference_images'] = array_values(array_filter($data['reference_images'] ?? []));

        $quote = $this->pricing($pixelforge)->quote(mb_strlen($data['prompt']), $data['size'], $data['quality'], count($data['reference_images']));

        $generation = DB::transaction(function () use ($request, $data, $quote) {
            // Lock the balance so two quick submissions can't both spend the same credits.
            $user = User::lockForUpdate()->findOrFail($request->user()->id);

            if ($user->balance < $quote['max']) {
                throw ValidationException::withMessages([
                    'credits' => 'Not enough credits. This generation can cost up to $'.Money::format($quote['max']).'; your balance is $'.Money::format($user->balance).'.',
                ]);
            }

            // Hold the most it can cost; the difference is refunded when the real price is known.
            $user->decrement('balance', $quote['max']);

            return $user->generations()->create([
                ...$data,
                'idempotency_key' => (string) Str::uuid(),
                'estimated_cost' => $quote['estimate'],
                'max_cost' => $quote['max'],
                'held' => $quote['max'],
            ]);
        });

        SubmitGeneration::dispatch($generation);

        return to_route('generations.index')->with('success', 'Generation started. It will update here as it progresses.');
    }

    private function pricing(PixelforgeClient $pixelforge): Pricing
    {
        try {
            return $pixelforge->pricing();
        } catch (HttpClientException $e) {
            report($e);

            throw ValidationException::withMessages(['pricing' => 'Pricing is unavailable right now. Please try again in a moment.']);
        }
    }
}
