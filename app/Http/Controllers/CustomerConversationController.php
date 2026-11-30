<?php

namespace App\Http\Controllers;

use App\Actions\NotifyOrderParticipants;
use App\Models\Order;
use App\Rules\PlainText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CustomerConversationController extends Controller
{
    private function order(string $token): Order
    {
        return Order::query()->where('conversation_token', $token)->where('conversation_expires_at', '>', now())->firstOrFail();
    }

    public function show(string $token): View
    {
        $order = $this->order($token);

        return view('messages.customer', ['reference' => $order->reference, 'token' => $token, 'closed' => ! $order->acceptsMessages(), 'messages' => $order->messages()->latest()->orderByDesc('id')->paginate(30)]);
    }

    public function store(Request $request, string $token, NotifyOrderParticipants $notify): RedirectResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:2000', new PlainText(multiline: true)]]);
        DB::transaction(function () use ($token, $data, $notify) {
            $order = Order::query()->where('conversation_token', $token)->where('conversation_expires_at', '>', now())->lockForUpdate()->firstOrFail();
            if (! $order->acceptsMessages()) {
                throw ValidationException::withMessages(['body' => MessageController::ClosedMessage]);
            }
            $order->messages()->create($data);
            $notify->handle($order, 'Nuovo messaggio dal cliente', null, true);
        }, 3);

        return redirect()->route('conversation.show', $token)->with('status', 'Messaggio inviato al team EA-Express.');
    }
}
