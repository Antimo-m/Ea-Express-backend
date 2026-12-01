<?php

namespace App\Http\Controllers\Api;

use App\Actions\AcknowledgeMessages;
use App\Actions\NotifyOrderParticipants;
use App\Http\Controllers\Controller;
use App\Http\Controllers\MessageController;
use App\Http\Resources\CustomerOrderResource;
use App\Models\Order;
use App\Rules\PlainText;
use App\Support\AccessGuard;
use App\Support\ConversationInbox;
use App\Support\CustomerOrderSelection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class CustomerMessageController extends Controller
{
    /** Pagina Messaggi: solo le spedizioni in cui è stato scambiato almeno un messaggio, dall'ultimo scambio. */
    public function conversations(Request $request, CustomerOrderSelection $selection, ConversationInbox $inbox): AnonymousResourceCollection
    {
        $filter = $request->validate(['filter' => ['nullable', 'in:all,unread,open,closed']])['filter'] ?? 'all';
        $page = $inbox->paginate($selection->query($request), false, fn ($query) => $query->withDisplayIdentity()->withReceiptStatus()->withLabelEligibility()->withRiders()->with('latestMessage'), 12, 'page', $filter);

        return CustomerOrderResource::collection($page);
    }

    public function index(Request $request, Order $order): JsonResponse
    {
        AccessGuard::hideUnless($order->customer_id === $request->user()->id);
        $messages = $order->messages()->latest()->orderByDesc('id')->paginate(30);

        return response()->json(['data' => $messages->getCollection()->map(fn ($m) => $m->conversationData()), 'meta' => ['current_page' => $messages->currentPage(), 'last_page' => $messages->lastPage(), 'closed' => ! $order->acceptsMessages(), 'closes_at' => $order->acceptsMessages() ? $order->conversationClosesAt()?->toIso8601String() : null]]);
    }

    public function store(Request $request, Order $order, NotifyOrderParticipants $notify): JsonResponse
    {
        AccessGuard::hideUnless($order->customer_id === $request->user()->id);
        $data = $request->validate(['body' => ['required', 'string', 'max:2000', new PlainText(multiline: true)], 'submission_key' => ['nullable', 'uuid']]);
        DB::transaction(function () use ($order, $data, $notify, $request): void {
            $locked = Order::where('customer_id', $request->user()->id)->lockForUpdate()->findOrFail($order->id);
            // 409 e non 403: un rifiuto per conversazione chiusa non deve contare verso la sospensione dell'accesso.
            abort_unless($locked->acceptsMessages(), 409, MessageController::ClosedMessage);
            if (! empty($data['submission_key'])) {
                $existing = $locked->messages()->where('submission_key', $data['submission_key'])->first();
                if ($existing) {
                    abort_unless($existing->body === $data['body'] && $existing->user_id === null, 409, 'Invio già utilizzato. Ricarica la conversazione.');

                    return;
                }
            }
            $message = $locked->messages()->make(['body' => $data['body']]);
            $message->submission_key = $data['submission_key'] ?? null;
            $message->save();
            $notify->handle($locked, 'Nuovo messaggio dal cliente', $request->user()->id, true);
        });

        return response()->json(['message' => 'Messaggio inviato.'], 201);
    }

    public function read(Request $request, Order $order, AcknowledgeMessages $acknowledge): JsonResponse
    {
        AccessGuard::hideUnless($order->customer_id === $request->user()->id);
        $acknowledge->handle($request, $order, true);

        return response()->json(['message' => 'Messaggi letti.']);
    }
}
