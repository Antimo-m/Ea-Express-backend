<?php

namespace App\Http\Controllers;

use App\Actions\AcknowledgeMessages;
use App\Actions\NotifyOrderParticipants;
use App\Models\Order;
use App\Models\OrderMessage;
use App\Models\User;
use App\Rules\PlainText;
use App\Support\ConversationInbox;
use App\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

class MessageController extends Controller
{
    private const string ReadOnlyMessage = 'Questa chat è seguita dal Rider assegnato: puoi solo leggerla.';

    public const string ClosedMessage = 'La spedizione è stata consegnata: la conversazione è chiusa e si può solo consultare.';

    public function index(Request $request): View
    {
        $orders = $this->conversations($request);
        $order = $orders->first();
        $messages = $order?->messages()->with('user')->latest()->orderByDesc('id')->paginate(30);

        return view('messages.index', [...compact('orders', 'order', 'messages'), 'oversight' => $order ? $this->oversight($request, $order) : null, 'riderFilter' => $this->riderFilter($request)]);
    }

    public function show(Request $request, Order $order): View|JsonResponse
    {
        Gate::authorize('view', $order);

        $messages = $order->messages()->with('user')->latest()->orderByDesc('id')->paginate(30);
        if ($request->expectsJson()) {
            $admin = $request->user()->role === UserRole::Admin;

            return response()->json(['data' => $messages->getCollection()->map(fn (OrderMessage $message) => [...$message->conversationData(), ...($admin ? ['author' => $this->author($message, $order->rider_id)] : [])]), 'meta' => ['current_page' => $messages->currentPage(), 'last_page' => $messages->lastPage()]]);
        }

        return view('messages.show', ['order' => $order, 'messages' => $messages, 'orders' => $this->conversations($request), 'oversight' => $this->oversight($request, $order), 'riderFilter' => $this->riderFilter($request)]);
    }

    /** @return LengthAwarePaginator<int, Order> */
    private function conversations(Request $request): LengthAwarePaginator
    {
        $rider = $request->user()->role === UserRole::Admin ? $request->query('rider') : null;
        $orders = Order::visibleTo($request->user())
            ->when($rider === 'none', fn ($query) => $query->whereNull('orders.rider_id'))
            ->when(is_string($rider) && $rider !== 'none', fn ($query) => $query->whereIn('orders.rider_id', User::where('slug', $rider)->select('id')));

        return app(ConversationInbox::class)->paginate($orders, true, fn ($query) => $query->withDisplayIdentity()->with(['latestMessage.user', 'rider', 'pickupRider:id,slug,name', 'deliveryRider:id,slug,name']), 15, 'conversations_page');
    }

    public function store(Request $request, Order $order, NotifyOrderParticipants $notify): RedirectResponse|JsonResponse
    {
        $this->authorizeConversation($request->user(), $order);
        abort_unless($order->acceptsMessages(), 409, self::ClosedMessage);
        $data = $request->validate(['body' => ['required', 'string', 'max:2000', new PlainText(multiline: true)], 'submission_key' => ['nullable', 'uuid']]);
        DB::transaction(function () use ($request, $order, $data, $notify) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $this->authorizeConversation($request->user(), $locked);
            // Il controllo sull'ordine bloccato esclude il messaggio che arriva insieme alla conferma di consegna.
            abort_unless($locked->acceptsMessages(), 409, self::ClosedMessage);
            if (! empty($data['submission_key'])) {
                $existing = $locked->messages()->where('submission_key', $data['submission_key'])->first();
                if ($existing) {
                    abort_unless($existing->body === $data['body'] && $existing->user_id === $request->user()->id, 409, 'Invio già utilizzato. Ricarica la conversazione.');

                    return;
                }
            }
            $message = $locked->messages()->make(['body' => $data['body']]);
            $message->submission_key = $data['submission_key'] ?? null;
            $message->user_id = $request->user()->id;
            $message->save();
            $notify->handle($locked, 'Nuovo messaggio', $request->user()->id, true);
        }, 3);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Messaggio inviato.'], 201);
        }

        return redirect()->route('messages.show', $order)->with('status', 'Messaggio inviato nella conversazione.');
    }

    public function read(Request $request, Order $order, AcknowledgeMessages $acknowledge): RedirectResponse|JsonResponse
    {
        Gate::authorize('update', $order);
        // Chi legge soltanto non lascia conferme: né «Consegnato» né «Letto».
        if ($request->user()->can('converse', $order)) {
            $acknowledge->handle($request, $order, false);
        }
        if ($request->expectsJson()) {
            return response()->json(['message' => 'Stato aggiornato.']);
        }

        return back()->with('status', 'Messaggi segnati come letti dal team.');
    }

    public function share(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeConversation($request->user(), $order);
        // Il link del cliente apre dati della consegna: non spetta al Rider incaricato del solo ritiro.
        abort_unless($order->recipientVisibleTo($request->user()), 403);
        $data = $request->validate(['action' => ['required', 'in:renew,revoke']]);
        DB::transaction(function () use ($request, $order, $data) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $this->authorizeConversation($request->user(), $locked);
            // Dopo la consegna si può solo revocare il link: rinnovarlo riaprirebbe una conversazione chiusa.
            abort_if($data['action'] === 'renew' && ! $locked->acceptsMessages(), 409, self::ClosedMessage);
            $locked->conversation_token = $data['action'] === 'renew' ? Str::random(64) : null;
            $locked->conversation_expires_at = $data['action'] === 'renew' ? now()->addDays(30) : null;
            $locked->save();
        });

        return back()->with('status', $data['action'] === 'renew' ? 'Nuovo link creato. Il precedente non è più valido.' : 'Accesso cliente revocato.');
    }

    /** L'Admin in sola lettura riceve un conflitto, non un accesso negato: la chat può essere passata a un Rider mentre era aperta. */
    private function authorizeConversation(User $user, Order $order): void
    {
        Gate::authorize('update', $order);
        abort_unless($user->can('converse', $order), 409, self::ReadOnlyMessage);
    }

    /**
     * Centro operativo dell'admin: chi ha scritto, quanto risponde il rider e se il cliente è in attesa.
     *
     * @return array{rider: ?User, rider_messages: int, admin_messages: int, other_staff_messages: int, customer_messages: int, last_rider_at: ?Carbon, average_reply_minutes: ?int, waiting_since: ?Carbon}|null
     */
    private function oversight(Request $request, Order $order): ?array
    {
        if ($request->user()->role !== UserRole::Admin) {
            return null;
        }
        $order->loadMissing(['rider', 'pickupRider', 'deliveryRider']);
        $messages = $order->messages()->with('user:id,role')->orderBy('created_at')->orderBy('id')->get(['id', 'user_id', 'created_at']);
        $replies = [];
        $pendingCustomerAt = null;
        foreach ($messages as $message) {
            if ($message->user_id === null) {
                $pendingCustomerAt ??= $message->created_at;
            } elseif ($pendingCustomerAt !== null) {
                $replies[] = $pendingCustomerAt->diffInMinutes($message->created_at);
                $pendingCustomerAt = null;
            }
        }
        $staff = $messages->whereNotNull('user_id');

        return [
            'rider' => $order->customerRider(),
            'rider_messages' => $order->rider_id ? $staff->where('user_id', $order->rider_id)->count() : 0,
            'admin_messages' => $staff->filter(fn (OrderMessage $message): bool => $message->user?->role === UserRole::Admin && $message->user_id !== $order->rider_id)->count(),
            'other_staff_messages' => $staff->filter(fn (OrderMessage $message): bool => $message->user?->role !== UserRole::Admin && $message->user_id !== $order->rider_id)->count(),
            'customer_messages' => $messages->whereNull('user_id')->count(),
            'last_rider_at' => $order->rider_id ? $staff->where('user_id', $order->rider_id)->last()?->created_at : null,
            'average_reply_minutes' => $replies ? (int) round(array_sum($replies) / count($replies)) : null,
            'waiting_since' => $pendingCustomerAt,
        ];
    }

    /**
     * Rider selezionabili nel filtro dell'admin (null per gli altri ruoli).
     *
     * @return array{selected: ?string, riders: Collection<int, User>}|null
     */
    private function riderFilter(Request $request): ?array
    {
        if ($request->user()->role !== UserRole::Admin) {
            return null;
        }

        return ['selected' => is_string($request->query('rider')) ? $request->query('rider') : null, 'riders' => User::where('role', UserRole::Rider)->orderBy('name')->get(['id', 'slug', 'name'])];
    }

    /** @return array{name: string, role: string, assigned: bool}|null */
    private function author(OrderMessage $message, ?int $riderId): ?array
    {
        if (! $message->user) {
            return null;
        }

        return ['name' => $message->user->name, 'role' => $message->user->role === UserRole::Admin ? 'Admin' : 'Rider', 'assigned' => $riderId !== null && $message->user_id === $riderId];
    }
}
