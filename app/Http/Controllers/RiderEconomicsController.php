<?php

namespace App\Http\Controllers;

use App\Http\Requests\ExpenseRequest;
use App\Support\AccessGuard;
use App\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

/**
 * L'unica operazione economica consentita al Rider: registrare una spesa propria (stesse regole delle spese
 * dell'Admin: periodo contabile aperto, invio idempotente). Gli incassi delle tariffe li registra solo l'Admin dal Bilancio.
 */
class RiderEconomicsController extends Controller
{
    public function storeExpense(ExpenseRequest $request): RedirectResponse|JsonResponse
    {
        AccessGuard::hideUnless($request->user()->role === UserRole::Rider && $request->user()->is_active);

        return app(ExpenseController::class)->store($request);
    }
}
