<?php

namespace App\Http\Controllers;

use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CreditController extends Controller
{
    /** Pack sizes in whole dollars. */
    public const PACKS = [5, 10, 25];

    /** A fake purchase: no payment is taken, the credits are simply added. */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', Rule::in(self::PACKS)],
        ]);

        $request->user()->increment('balance', $data['amount'] * Money::NANOS_PER_DOLLAR);

        return back()->with('success', "Added \${$data['amount']}.00 in credits.");
    }
}
