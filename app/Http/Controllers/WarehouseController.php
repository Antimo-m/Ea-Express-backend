<?php

namespace App\Http\Controllers;

use App\Actions\AssignOrderRider;
use App\Models\Order;
use App\Models\User;
use App\Support\OperationalAssignees;
use App\Support\PublicReferences;
use App\Support\WarehouseBoard;
use App\UserRole;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class WarehouseController extends Controller
{
    public function index(Request $request, WarehouseBoard $board): View
    {
        $filters = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'], 'view' => ['nullable', 'in:present,movements,recover,returns'],
            'q' => ['nullable', 'string', 'max:100'], 'customer_id' => ['nullable', 'uuid', 'exists:users,slug'],
            'city' => ['nullable', 'string', 'max:100'], 'postal_code' => ['nullable', 'digits_between:1,5'],
            'pickup_rider_id' => ['nullable', 'uuid', 'exists:users,slug'], 'delivery_rider_id' => ['nullable', 'uuid', 'exists:users,slug'],
            'deposited' => ['nullable', 'date_format:Y-m-d'], 'scheduled' => ['nullable', 'date_format:Y-m-d'],
            'urgency' => ['nullable', 'in:urgent,standard'], 'assignment' => ['nullable', 'in:assigned,missing,returns'], 'late' => ['nullable', 'boolean'],
        ]);
        $filters = PublicReferences::ids($filters);
        $today = now('Europe/Rome')->startOfDay();
        $day = isset($filters['date']) ? Carbon::createFromFormat('!Y-m-d', $filters['date'], 'Europe/Rome') : $today->copy();
        $view = $filters['view'] ?? 'present';
        $orders = match ($view) {
            'recover' => $board->page($board->filter(Order::query()->toRecover(), $filters)),
            'returns' => $board->page($board->filter($board->openReturns(), $filters)),
            'present' => $board->page($board->filter($board->present($day), $filters)),
            default => null,
        };

        return view('warehouse.index', [
            'day' => $day, 'today' => $today, 'view' => $view, 'orders' => $orders,
            'movements' => $view === 'movements' ? $board->movements($day) : null,
            'scheduled' => $day->greaterThan($today) ? $board->scheduled($day)->count() : null,
            'summary' => $board->summary(),
            'riders' => app(OperationalAssignees::class)->query($request->user())->orderBy('name')->orderBy('id')->get(['id', 'slug', 'name', 'email']),
            'filterRiders' => User::where(fn ($people) => $people->whereIn('role', [UserRole::Rider, UserRole::Admin]))->whereNull('closed_at')->orderBy('name')->get(['id', 'slug', 'name', 'email']),
            'customers' => User::where('role', UserRole::Customer)->whereIn('id', Order::query()->inWarehouse()->select('customer_id'))->orderBy('name')->get(['id', 'slug', 'name', 'email']),
        ]);
    }

    public function assign(Request $request, AssignOrderRider $assign): RedirectResponse
    {
        $data = $request->validate([
            'rider_id' => ['required', 'uuid', app(OperationalAssignees::class)->rule($request->user())],
            'orders' => ['required', 'array', 'min:1', 'max:'.AssignOrderRider::BulkLimit],
            'orders.*' => ['integer', 'min:1'],
        ], ['rider_id.required' => 'Scegli il Rider di spedizione.', 'rider_id.exists' => 'Il Rider scelto non è più attivo o disponibile.', 'orders.required' => 'Seleziona almeno un pacco.']);
        $versions = array_map(intval(...), $data['orders']);
        $data = PublicReferences::ids(['rider_id' => $data['rider_id']]);
        $assigned = $assign->warehouse($request->user(), $versions, $data['rider_id']);
        $name = User::whereKey($data['rider_id'])->value('name');
        $unchanged = count($versions) - $assigned;

        return back()->with('status', ($assigned === 1 ? '1 pacco assegnato a ' : $assigned.' pacchi assegnati a ').$name.'.'.($unchanged ? ' '.($unchanged === 1 ? '1 era già assegnato' : $unchanged.' erano già assegnati').' alla stessa persona.' : ''));
    }
}
