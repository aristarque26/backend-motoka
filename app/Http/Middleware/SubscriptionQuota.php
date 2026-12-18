<?php

namespace App\Http\Middleware;

use App\Models\Abonnement;
use App\Models\Agence;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SubscriptionQuota
{
    public function handle(Request $request, Closure $next, string $resource)
    {
        $user = $request->user();
        abort_unless(in_array($user->role_enum, ['superAdmin', 'adminAgence'], true)
            || ($user->role_enum === 'adminSuccursale' && in_array($resource, ['utilisateurs', 'vehicules'], true)), 403);
        $id = $user->role_enum === 'superAdmin' ? $request->input('Idagence') : $user->Idagence;
        abort_unless(is_numeric($id), 422, 'Agence requise.');

        return DB::transaction(function () use ($id, $request, $next, $resource) {
            $agency = Agence::lockForUpdate()->findOrFail($id);
            $plan = Abonnement::where('slug', $agency->plan_enum)->firstOrFail();
            $relation = $resource === 'utilisateurs' ? 'users' : $resource;
            $limit = $plan->{'max_'.$resource};
            if ($agency->$relation()->count() >= $limit) {
                return response()->json([
                    'message' => "Quota atteint pour la formule $plan->nomAgence ($limit $resource).",
                ], 403);
            }

            return $next($request);
        });
    }
}
