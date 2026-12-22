<?php

namespace App\Http\Controllers\API;

use App\Services\RecordHistory;

use App\Http\Controllers\Controller;
use App\Models\Abonnement;
use App\Models\Agence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AbonnementController extends Controller
{
    public function __construct()
    {
        $this->middleware('role:superAdmin')->only(['update', 'renew']);
    }

    public function index()
    {
        return Abonnement::orderBy('prix_mensuel')->get();
    }

    public function show($id)
    {
        return Abonnement::findOrFail($id);
    }

    public function update(Request $request, $id)
    {
        $plan = Abonnement::findOrFail($id);
        $data = $request->validate([
            'description' => 'sometimes|required|string|max:50',
            'prix_mensuel' => 'sometimes|required|numeric|decimal:0,2|min:0|max:9999999999999.99',
            'prix_annuel' => 'sometimes|required|numeric|decimal:0,2|min:0|max:9999999999999.99',
            'max_succursales' => 'sometimes|required|integer|min:0|max:2147483647',
            'max_vehicules' => 'sometimes|required|integer|min:0|max:2147483647',
            'max_utilisateurs' => 'sometimes|required|integer|min:1|max:2147483647',
        ]);
        $plan->update($data);

        return ['success' => true, 'data' => $plan->refresh()];
    }

    public function summary(Request $request, int $id)
    {
        $user = $request->user();
        abort_unless($user->role_enum === 'superAdmin' ||
            (in_array($user->role_enum, ['adminAgence', 'adminSuccursale'], true) && (int) $user->Idagence === $id), 403);

        $agency = Agence::findOrFail($id);
        if ($request->rubrique === 'historique') {
            abort_if($user->role_enum === 'adminSuccursale', 403);
            return RecordHistory::page($request, DB::table('historique_abonnements')->where('Idagence', $id)
                ->select('id','action','plan','expiration','tarif','devise','created_at')->latest('id'));
        }
        $expiry = $agency->ExpirationDate;
        return [
            'agence' => $agency->only(['Idagence', 'nom', 'statut_enum']),
            'plan' => Abonnement::where('slug', $agency->plan_enum)->firstOrFail(),
            'expiration' => $expiry?->toDateString(),
            'expire' => $expiry && $expiry->lt(today()),
            'usage' => $agency->consumption(),
            'historique' => $user->role_enum === 'adminSuccursale' ? [] : DB::table('historique_abonnements')->where('Idagence', $id)
                ->latest('id')->limit(20)->get(['id', 'action', 'plan', 'expiration', 'tarif', 'devise', 'created_at']),
        ];
    }

    public function renew(Request $request, int $id)
    {
        $data = $request->validate([
            'periode' => 'required|in:mensuel,annuel',
            'expiration' => 'present|nullable|date_format:Y-m-d',
            'plan' => 'required|string',
            'tarif' => 'required|numeric',
        ]);

        return DB::transaction(function () use ($data, $id) {
            $agency = Agence::lockForUpdate()->findOrFail($id);
            $plan = Abonnement::where('slug', $agency->plan_enum)->lockForUpdate()->firstOrFail();
            $price = $plan->{'prix_'.$data['periode']};
            $expiry = $agency->ExpirationDate;
            abort_if($data['expiration'] !== $expiry?->toDateString() || $data['plan'] !== $plan->slug ||
                (float) $data['tarif'] !== (float) $price, 409, 'Abonnement modifié. Actualisez avant de confirmer.');

            $start = $expiry && $expiry->gt(today()) ? $expiry->startOfDay() : today();
            $agency->ExpirationDate = $start->addMonthsNoOverflow($data['periode'] === 'annuel' ? 12 : 1);
            $agency->IdAbonnement = $plan->getKey();
            $agency->save();
            $agency->recordSubscription($data['periode'], $price, $plan->devise);

            return ['expiration' => $agency->ExpirationDate->toDateString()];
        });
    }
}
