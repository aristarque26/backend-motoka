<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class ActiveAccount
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        abort_unless($user instanceof \App\Models\User, 403);
        if (!$user->est_actif || $user->agencyIsInactive()) {
            $user->tokens()->delete();
            return response()->json(['message' => 'Compte désactivé.'], 401);
        }

        if ($user->role_enum === 'adminSuccursale' && !$request->is('api/logout', 'api/me')
            && (!$user->Idsuccursale || !$user->succursale()->where('Idagence', $user->Idagence)->exists())) {
            return response()->json(['message' => 'Aucune succursale affectée.'], 403);
        }

        return $next($request);
    }
}
