<?php

namespace App\Http\Controllers;

use App\Actions\CreateOrder;
use App\Actions\TransitionOrder;
use App\Http\Requests\StoreOrderRequest;
use App\Http\Requests\UpdateOrderStatusRequest;
use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use App\Support\CheckoutReview;
use App\Support\OrderDetail;
use App\Support\OrderHistory;
use App\Support\OrderSelection;
use App\Support\PublicReferences;
use App\Support\RecipientPrivacy;
use App\Support\RecipientRisk;
use App\UserRole;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class OrderController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        $section = $request->route()->getName();
        $selection = app(OrderSelection::class);
        $query = $selection->query($request, $section)->withDisplayIdentity()->withRiders();
        if ($section !== 'orders.history') {
            $query->with(['events' => fn ($events) => $events->whereNull('delay_action')->latest()->orderByDesc('id')->limit(4)]);
        }
        $title = match ($section) {
            'orders.incoming' => 'Ordini in entrata', 'orders.in-progress' => 'Spedizioni in corso', default => 'Storico ordini'
        };

        $archive = $section === 'orders.history' ? app(OrderHistory::class)->page($query, $request) : [];
        $orders = $archive['orders'] ?? $query->latest()->orderByDesc('id')->paginate(20)->withQueryString();
        // Le spedizioni consegnate senza messaggi non offrono più la chat: una sola query per la pagina mostrata.
        EloquentCollection::make($orders->items())->loadExists('messages');

        if (isset($archive['archiveDays']) && $archive['archiveDays']->currentPage() > $archive['archiveDays']->lastPage()) {
            return redirect()->route($section, [...$request->except(['day', 'day_page']), 'page' => $archive['archiveDays']->lastPage()]);
        }

        RecipientPrivacy::applyAll($orders->getCollection(), $request->user());
        if ($orders->currentPage() > $orders->lastPage()) {
            return redirect()->route($section, [...$request->query(), $orders->getPageName() => $orders->lastPage()]);
        }

        $data = [...$archive, 'orders' => $orders, 'recipientRisks' => app(RecipientRisk::class)->forOrders($orders->getCollection()->reject(fn (Order $order): bool => $order->recipientIsMasked())), 'title' => $title, 'section' => $section];
        if ($section === 'orders.history' && $request->header('X-Order-History') === 'day') {
            return view('orders.history-day', $data);
        }

        return view('orders.index', [...$data, 'customers' => User::where('role', UserRole::Customer)->whereIn('id', $selection->query($request, $section, false)->select('customer_id'))->orderBy('name')->get(['id', 'slug', 'name', 'email']), 'riders' => User::where(fn ($riders) => $riders->whereIn('id', $selection->query($request, $section, false)->select('rider_id'))
            ->when($request->user()->role === UserRole::Admin, fn ($admin) => $admin->orWhereIn('id', Order::query()->whereNotNull('pickup_rider_id')->select('pickup_rider_id'))->orWhereIn('id', Order::query()->whereNotNull('delivery_rider_id')->select('delivery_rider_id'))))->orderBy('name')->get(['id', 'slug', 'name', 'email']), 'printableCount' => $selection->query($request, 'orders.in-progress')->where('parcel_count', '>', 0)->count(), 'currentCount' => $selection->query($request, 'orders.in-progress', false)->count()]);
    }

    public function create(): View
    {
        return view('orders.create', ['customers' => User::where('role', UserRole::Customer)->where('is_active', true)->orderBy('name')->get(['id', 'slug', 'name', 'email', 'sender_type', 'business_type', 'business_description'])]);
    }

    public function store(StoreOrderRequest $request, CreateOrder $create, CheckoutReview $review): RedirectResponse|View
    {
        if (! $request->filled('checkout_token')) {
            return view('orders.checkout', ['review' => $review->preview($request->user(), $request->validated())]);
        }

        try {
            $order = $create->handle($request->user(), $request->validated());
        } catch (ValidationException $exception) {
            $exception->redirectTo(route('orders.create'));
            throw $exception;
        }

        return redirect()->route('orders.show', $order)->with('status', 'Richiesta creata.');
    }

    public function editCheckout(StoreOrderRequest $request): RedirectResponse
    {
        return redirect()->route('orders.create')->withInput($request->safe()->except('checkout_token'));
    }

    public function show(Order $order): View
    {
        Gate::authorize('view', $order);

        return app(OrderDetail::class)->view($order);
    }

    public function update(UpdateOrderStatusRequest $request, Order $order, TransitionOrder $transition): RedirectResponse|JsonResponse
    {
        $transition->handle($order, $request->user(), PublicReferences::ids($request->validated()));

        if ($request->expectsJson()) {
            $order->refresh();
            // Chi annulla o conclude il proprio compito può non vedere più l'ordine: si torna all'elenco.
            if ($request->user()->cannot('view', $order)) {
                return response()->json(['message' => 'Stato aggiornato.', 'redirect' => route('dashboard')]);
            }

            // Accettazione e annullamento aggiungono nuovi riquadri (incaricati, restituzione): la pagina si ricarica.
            if ($order->usesLogistics() && in_array($order->status, [OrderStatus::Accepted, OrderStatus::Cancelled], true)) {
                return response()->json(['message' => 'Stato aggiornato.', 'redirect' => route('orders.show', $order)]);
            }

            return response()->json(['message' => 'Stato aggiornato.', 'status' => $order->status->value, 'version' => $order->version, 'html' => app(OrderDetail::class)->view($order)->render()]);
        }

        return redirect()->route('orders.show', $order)->with('status', 'Stato aggiornato.');
    }
}
