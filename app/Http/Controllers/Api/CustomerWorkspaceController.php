<?php

namespace App\Http\Controllers\Api;

use App\Actions\ChangePassword;
use App\Actions\UpdateProfile;
use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerOrderResource;
use App\Models\Order;
use App\OrderStatus;
use App\Rules\SafePasswordLength;
use App\Rules\UnchangedAccountEmail;
use App\Support\AccountSessionRevocation;
use App\Support\CustomerIdentity;
use App\Support\NotificationInbox;
use App\Support\OrderStatistics;
use App\Support\PasswordPolicy;
use App\Support\PortalTextPolicy;
use App\Support\ReportingPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class CustomerWorkspaceController extends Controller
{
    public function dashboard(Request $request): JsonResponse
    {
        $base = Order::where('customer_id', $request->user()->id);
        $active = (clone $base)->whereNotIn('status', OrderStatus::closed());

        return response()->json(['metrics' => [
            'active' => (clone $active)->count(),
            'pickups' => (clone $active)->whereDoesntHave('events', fn ($q) => $q->where('status', OrderStatus::PickedUp))->count(),
            'delivered' => (clone $base)->where('status', OrderStatus::Delivered)->count(),
            'attention' => (clone $base)->whereIn('status', ['delivery_issue', 'delivery_attempted', 'rejected'])->count(),
            'unread' => $request->user()->unreadNotifications()->count(),
        ], 'month_recap' => $this->monthRecap($base), 'live_order' => ($liveOrder = (clone $active)->withDisplayIdentity()->withReceiptStatus()->withLabelEligibility()->withRiders()->whereNotNull('rider_id')->latest('updated_at')->orderByDesc('id')->first()) ? new CustomerOrderResource($liveOrder) : null, 'recent' => CustomerOrderResource::collection((clone $base)->withDisplayIdentity()->withReceiptStatus()->withLabelEligibility()->withRiders()->latest()->orderByDesc('id')->limit(3)->get()), 'next_pickups' => CustomerOrderResource::collection((clone $active)->withDisplayIdentity()->withReceiptStatus()->withLabelEligibility()->withRiders()->whereDoesntHave('events', fn ($q) => $q->where('status', OrderStatus::PickedUp))->orderBy('pickup_date')->orderBy('pickup_from')->orderBy('id')->limit(3)->get())]);
    }

    /**
     * Riepilogo del mese per la panoramica: stessi conteggi della pagina Statistiche (richieste create nel mese,
     * di cui consegnate), più i cinque mesi precedenti per il grafico.
     *
     * @return array{month: string, shipments: int, delivered: int, months: list<array{month: string, shipments: int, delivered: int}>}
     */
    private function monthRecap(Builder $orders): array
    {
        $now = now('Europe/Rome');
        $period = new ReportingPeriod($now->copy()->startOfMonth()->subMonthsNoOverflow(5), $now->copy()->endOfMonth());
        $volumes = collect(app(OrderStatistics::class)->customerReport(clone $orders, $period)['months'])->keyBy('month');
        $months = [];
        for ($month = $period->start->copy(); $month->lte($period->end); $month->addMonthNoOverflow()) {
            $key = $month->format('Y-m');
            $months[] = ['month' => $key, 'shipments' => (int) ($volumes[$key]['shipments'] ?? 0), 'delivered' => (int) ($volumes[$key]['delivered'] ?? 0)];
        }
        $current = end($months);

        return ['month' => $current['month'], 'shipments' => $current['shipments'], 'delivered' => $current['delivered'], 'months' => $months];
    }

    public function notifications(Request $request): JsonResponse
    {
        if ($request->boolean('grouped')) {
            $groups = app(NotificationInbox::class)->groups($request->user());

            return response()->json(['data' => $groups->items(), 'meta' => ['current_page' => $groups->currentPage(), 'last_page' => $groups->lastPage(), 'unread' => $request->user()->unreadNotifications()->count()]]);
        }
        $items = $request->user()->notifications()->latest()->orderByDesc('id')->paginate(20);

        $slugs = Order::whereIn('id', $items->getCollection()->map(fn ($item) => $item->data['order_id']))->pluck('slug', 'id')->all();

        return response()->json(['data' => $items->getCollection()->map(fn ($item) => app(NotificationInbox::class)->item($item, $slugs)), 'meta' => ['current_page' => $items->currentPage(), 'last_page' => $items->lastPage(), 'unread' => $request->user()->unreadNotifications()->count()]]);
    }

    public function feed(Request $request, NotificationInbox $inbox): JsonResponse
    {
        return response()->json($inbox->feed($request->user()));
    }

    public function history(Request $request, Order $order, NotificationInbox $inbox): JsonResponse
    {
        return response()->json($inbox->history($request->user(), $order->id));
    }

    public function readNotification(Request $request, string $id): JsonResponse
    {
        $request->user()->notifications()->findOrFail($id)->markAsRead();

        return response()->json(['message' => 'Notifica letta.']);
    }

    public function readAll(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(['message' => 'Notifiche lette.']);
    }

    public function profile(Request $request, UpdateProfile $update): JsonResponse
    {
        $request->merge(PortalTextPolicy::normalizeFields($request->only(['name', 'first_name', 'last_name', 'business_type', 'business_description'])));
        $data = $request->validate([...CustomerIdentity::rules(), ...CustomerIdentity::nameRules($request->input('sender_type', $request->user()->sender_type) === 'private'), 'email' => [new UnchangedAccountEmail($request->user())]]);
        $update->handle($request->user(), CustomerIdentity::accountAttributes(Arr::except($data, ['email']), $request->user()->sender_type));

        return response()->json(['message' => 'Profilo aggiornato.']);
    }

    public function preferences(Request $request): JsonResponse
    {
        $data = $request->validate(['notify_orders' => ['required', 'boolean'], 'notify_messages' => ['required', 'boolean']]);
        $user = $request->user();
        $user->notify_orders = $data['notify_orders'];
        $user->notify_messages = $data['notify_messages'];
        $user->save();

        return response()->json(['message' => 'Preferenze salvate.']);
    }

    public function password(Request $request): JsonResponse
    {
        $data = $request->validate(['current_password' => ['bail', 'required', 'string', new SafePasswordLength, 'current_password:customer'], 'password' => [...PasswordPolicy::rules(), 'confirmed']]);
        app(ChangePassword::class)->handle($request->user(), $data['current_password'], $data['password']);
        app(AccountSessionRevocation::class)->invalidateCurrent($request);

        return response()->json(['message' => 'Password aggiornata. Accedi nuovamente.', 'csrf_token' => csrf_token()]);
    }
}
