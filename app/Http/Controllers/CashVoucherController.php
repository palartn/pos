<?php

namespace App\Http\Controllers;

use App\Models\CashMovement;
use Illuminate\Http\Request;

class CashVoucherController extends Controller
{
    public function show(Request $request, CashMovement $cashMovement)
    {
        abort_unless($request->user()?->can('cashbox.manage'), 403);

        $cashMovement->load(['shift.user', 'user', 'canceller', 'reversed']);

        return view('cash-voucher', [
            'm' => $cashMovement,
            'autoprint' => $request->boolean('autoprint'),
        ]);
    }
}
