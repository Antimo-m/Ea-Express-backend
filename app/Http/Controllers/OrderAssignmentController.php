<?php

namespace App\Http\Controllers;

use App\Actions\AssignOrderRider;
use App\Models\Order;
use App\Support\OperationalAssignees;
use App\Support\OrderDetail;
use App\Support\PublicReferences;
use App\Support\TextFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OrderAssignmentController extends Controller
{
    public function update(Request $request, Order $order, AssignOrderRider $assign): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'role' => ['required', 'in:pickup,delivery'],
            'rider_id' => ['required_if:role,pickup', 'nullable', 'uuid', app(OperationalAssignees::class)->rule($request->user())],
            'version' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:500', ...TextFields::description(multiline: true)],
        ], ['rider_id.required_if' => 'Il Rider di ritiro è obbligatorio.', 'rider_id.exists' => 'Seleziona una persona attiva e disponibile.']);
        $data = PublicReferences::ids($data);
        $assign->handle($request->user(), $order, $data['role'], $data['rider_id'] ?? null, (int) $data['version'], $data['reason'] ?? null);
        $message = $data['role'] === 'pickup' ? 'Rider di ritiro aggiornato.' : 'Rider di spedizione aggiornato.';
        if ($request->expectsJson()) {
            $order->refresh();

            return response()->json(['message' => $message, 'status' => $order->status->value, 'version' => $order->version, 'html' => app(OrderDetail::class)->view($order)->render()]);
        }

        return back()->with('status', $message);
    }
}
