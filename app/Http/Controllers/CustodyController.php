<?php

namespace App\Http\Controllers;

use App\Actions\MoveCustody;
use App\Models\Order;
use App\Support\AccessGuard;
use App\Support\OrderDetail;
use App\Support\TextFields;
use App\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Conferme fisiche del Rider: deposito in magazzino e presa in carico del pacco. */
class CustodyController extends Controller
{
    public function deposit(Request $request, Order $order, MoveCustody $custody): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'reason' => ['nullable', 'string', 'max:500', ...TextFields::description(multiline: true)]]);
        $custody->deposit($request->user(), $order, (int) $data['version'], $data['reason'] ?? null);

        return $this->respond($request, $order, 'Pacco in magazzino. Deposito registrato.');
    }

    public function collect(Request $request, Order $order, MoveCustody $custody): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $custody->collect($request->user(), $order, (int) $data['version']);

        return $this->respond($request, $order, 'Pacco preso in carico: ora è in transito.');
    }

    public function collectMany(Request $request, MoveCustody $custody): RedirectResponse
    {
        AccessGuard::hideUnless($request->user()->role === UserRole::Rider);
        $data = $request->validate(['orders' => ['required', 'array', 'min:1', 'max:100'], 'orders.*' => ['integer', 'min:1']], ['orders.required' => 'Seleziona almeno un pacco.']);
        $count = $custody->collectMany($request->user(), array_map(intval(...), $data['orders']));

        return redirect()->route('rider-operations.mine')->with('status', $count === 1 ? '1 pacco preso dal magazzino.' : $count.' pacchi presi dal magazzino.');
    }

    private function respond(Request $request, Order $order, string $message): RedirectResponse|JsonResponse
    {
        $order->refresh();
        $visible = $request->user()->can('view', $order);
        if ($request->expectsJson()) {
            return response()->json($visible
                ? ['message' => $message, 'status' => $order->status->value, 'version' => $order->version, 'html' => app(OrderDetail::class)->view($order)->render()]
                : ['message' => $message, 'redirect' => route('rider-operations.mine')]);
        }
        $target = $visible && ! $request->boolean('stay') ? redirect()->route('orders.show', $order) : redirect()->route($request->user()->role === UserRole::Rider ? 'rider-operations.mine' : 'warehouse.index');

        return $target->with('status', $message);
    }
}
