<?php

namespace App\Http\Controllers;

use App\Actions\ManageOrderReturn;
use App\Models\OrderReturn;
use App\Support\AccessGuard;
use App\Support\OperationalAssignees;
use App\Support\PublicReferences;
use App\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OrderReturnController extends Controller
{
    public function update(Request $request, OrderReturn $return, ManageOrderReturn $returns): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        $admin = $user->role === UserRole::Admin;
        AccessGuard::hideUnless($admin || $return->rider_id === $user->id);
        $data = $request->validate([
            'action' => ['required', $admin ? 'in:assign,collect,complete,deposit' : 'in:collect,complete'],
            'version' => ['required', 'integer', 'min:1'],
            'rider_id' => ['exclude_unless:action,assign', 'required', 'uuid', app(OperationalAssignees::class)->rule($user)],
        ], ['rider_id.required' => 'Scegli chi restituisce il pacco.']);
        $data = PublicReferences::ids($data);
        $version = (int) $data['version'];
        match ($data['action']) {
            'assign' => $returns->assign($user, $return, $data['rider_id'], $version),
            'collect' => $returns->collect($user, $return, $version),
            'complete' => $returns->complete($user, $return, $version),
            'deposit' => $returns->deposit($user, $return, $version),
        };
        $message = match ($data['action']) {
            'assign' => 'Restituzione assegnata.', 'collect' => 'Pacco preso per la restituzione.',
            'complete' => 'Restituzione completata.', 'deposit' => 'Rientro in magazzino registrato.',
        };

        return $request->expectsJson() ? response()->json(['message' => $message]) : back()->with('status', $message);
    }
}
