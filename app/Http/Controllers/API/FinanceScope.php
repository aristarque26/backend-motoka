<?php

namespace App\Http\Controllers\API;

use App\Models\Depense;
use App\Models\Succursale;
use App\Models\TransactionFinance;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

trait FinanceScope
{
    private function access(Request $request, bool $write = false): void
    {
        $actor = $request->user();
        $roles = ['superAdmin', 'adminAgence', 'adminSuccursale'];
        abort_unless(in_array($actor->role_enum, $roles, true), 403);
        abort_if($actor->role_enum !== 'superAdmin' && !$actor->Idagence, 403);
        abort_if($actor->role_enum === 'adminSuccursale' && !$actor->Idsuccursale, 403);
    }

    private function scoped(Request $request, bool $expense)
    {
        $this->access($request);
        $actor = $request->user();
        $query = $expense ? Depense::query() : TransactionFinance::query();
        if ($actor->role_enum !== 'superAdmin') {
            $query->where('Idagence', $actor->Idagence);
            if ($actor->Idsuccursale) {
                $query->where('Idsuccursale', $actor->Idsuccursale);
            }
        }
        return $query;
    }

    private function filtered(Request $request, bool $expense)
    {
        $query = $this->scoped($request, $expense);
        $filters = $request->validate([
            'Idagence' => 'sometimes|integer|min:1', 'Idsuccursale' => 'sometimes|integer|min:1',
            'devise' => 'sometimes|in:CDF,USD', 'date' => 'sometimes|date_format:Y-m-d',
            'du' => 'sometimes|date_format:Y-m-d',
            'au' => 'sometimes|date_format:Y-m-d'.($request->filled('du') ? '|after_or_equal:du' : ''),
            'page' => 'sometimes|integer|min:1', 'type' => 'sometimes|string|max:40',
        ]);
        foreach (['Idagence', 'Idsuccursale', 'devise'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (isset($filters['type'])) {
            $query->where($expense ? 'typeDepense_ENUM' : 'Type_Transaction_Enum', $filters['type']);
        }
        $date = $expense ? 'Date_Depense' : 'Date_Paiement';
        $start = $filters['date'] ?? $filters['du'] ?? null;
        $end = $filters['date'] ?? $filters['au'] ?? null;
        if ($start) {
            $query->where($date, '>=', Carbon::parse($start, 'Africa/Lubumbashi')->utc());
        }
        if ($end) {
            $query->where($date, '<', Carbon::parse($end, 'Africa/Lubumbashi')->addDay()->utc());
        }
        return $query;
    }

    private function entries(Request $request, bool $expense)
    {
        $query = $this->filtered($request, $expense)
            ->with('agence:Idagence,nom', 'succursale:Idsuccursale,nom')
            ->latest($expense ? 'Date_Depense' : 'Date_Paiement')
            ->latest($expense ? 'IdDepense' : 'IdTransactionFinance');
        if (!$expense) {
            $query->with('course:Idcource,nomCourse,frais_fret', 'chauffeur:Idchauffeur,nomChauffeur');
        }
        $request->validate(['q' => 'nullable|string|max:100']);
        if ($request->filled('q')) {
            $text = trim($request->input('q'));
            $pattern = '%'.$text.'%';
            $query->where(function ($match) use ($expense, $text, $pattern) {
                $match->where($expense ? 'Libelle' : 'description', 'like', $pattern);
                if (!$expense) $match->orWhere('reference_paiement', 'like', $pattern);
                $match->orWhereIn('Idcource', \App\Models\Course::query()
                    ->select('Idcource')->where('nomCourse', 'like', $pattern));
                if (preg_match('/^#?([0-9]+)$/', $text, $found)) {
                    $match->orWhere('Idcource', $found[1]);
                }
            });
        }
        return ['success' => true, 'data' => $request->has('page') ? $query->paginate(20) : $query->get()];
    }

    private function record(Request $request, bool $expense)
    {
        $actor = $request->user();
        $driver = $expense && $actor->role_enum === 'chauffeur';
        if ($driver) {
            abort_unless($actor->Idagence, 403);
            $request->merge(['Idsuccursale' => $actor->Idsuccursale]);
        } else {
            $this->access($request, true);
        }
        $root = $actor->role_enum === 'superAdmin';
        $date = $expense ? 'Date_Depense' : 'Date_Paiement';
        $data = $request->validate([
            'Idagence' => ($root ? 'required' : 'sometimes').'|integer|exists:agences,Idagence',
            'Idsuccursale' => 'nullable|integer',
            'reference_saisie' => 'required|string|max:64',
            'devise' => 'required|in:CDF,USD',
            'mode_paiement_Enum' => 'required|in:especes,carte_bancaire,m_pesa,orange_money,airtel_money',
            $date => 'required|date_format:Y-m-d|before_or_equal:'.now('Africa/Lubumbashi')->toDateString(),
            ($expense ? 'Montant' : 'montant') => 'required|numeric|decimal:0,2|min:0.01|max:9999999999999.99',
            'Idcource' => $expense ? 'nullable|integer|min:1' : 'prohibited', 'IdMaintenance' => 'prohibited', 'IdSalaireChauffeur' => 'prohibited',
        ] + ($expense ? [
            'Idvehicule' => 'nullable|integer|min:1',
            'litres' => 'nullable|numeric|decimal:0,2|gt:0|max:99999999.99',
            'poste' => 'nullable|in:peage,stationnement,mission,reparation',
            'Libelle' => 'required|string|max:50',
            'typeDepense_ENUM' => 'required|in:carburant,salaire,maintenance,assurance,taxe,autre',
            'justificatif_url' => 'nullable|url|max:50',
        ] : [
            'description' => 'required|string|max:255',
            'Type_Transaction_Enum' => 'required|in:autre,abonnements,course,colis',
            'reference_paiement' => 'nullable|string|max:50',
        ]));
        if (!$root) {
            abort_if(isset($data['Idagence']) && $data['Idagence'] != $actor->Idagence, 403);
            $data['Idagence'] = $actor->Idagence;
            if ($actor->Idsuccursale) {
                abort_if(isset($data['Idsuccursale']) && $data['Idsuccursale'] != $actor->Idsuccursale, 403);
                $data['Idsuccursale'] = $actor->Idsuccursale;
            }
        }
        if (isset($data['Idsuccursale'])) {
            abort_unless(Succursale::whereKey($data['Idsuccursale'])->where('Idagence', $data['Idagence'])->exists(),
                422, 'Succursale hors agence.');
        }
        $data['Idsuccursale'] ??= null;
        $data['saisi_par'] = $actor->id;
        if ($driver) {
            abort_if($data['typeDepense_ENUM'] === 'salaire', 403);
        }
        if ($expense) {
            $category = $data['typeDepense_ENUM'];
            abort_if(isset($data['poste']) && $category !== ($data['poste'] === 'reparation' ? 'maintenance' : 'autre'),
                422, 'Poste incompatible avec la catégorie.');
            abort_if(isset($data['litres']) && $category !== 'carburant', 422, 'Volume réservé au carburant.');
            if (isset($data['Idcource'])) {
                $trip = \App\Models\Course::where('Idagence',$data['Idagence'])->findOrFail($data['Idcource']);
                abort_if($driver && (!$actor->chauffeur || $actor->chauffeur->Idchauffeur != $trip->Idchauffeur),403);
                abort_if($trip->statut_enum === 'annulee',409,'Course annulée.');
                abort_if($data['Idsuccursale'] && $data['Idsuccursale'] != $trip->Idsuccursale,403);
                abort_if(isset($data['Idvehicule']) && $trip->Idvehicule != $data['Idvehicule'],422,'Véhicule différent de celui de la course.');
                $data['Idsuccursale'] = $trip->Idsuccursale;
                $data['Idvehicule'] = $trip->Idvehicule;
            } elseif (isset($data['Idvehicule'])) {
                abort_if($driver,403,'Sélectionnez votre course pour rattacher le véhicule.');
                $vehicle = \App\Models\Vehicule::where('Idagence',$data['Idagence'])->findOrFail($data['Idvehicule']);
                abort_if($data['Idsuccursale'] && $data['Idsuccursale'] != $vehicle->Idsuccursale,403);
                $data['Idsuccursale'] = $vehicle->Idsuccursale;
            }
        }
        $query = $driver ? Depense::where('saisi_par', $actor->id) : $this->scoped($request, $expense);
        $entry = DB::transaction(function () use ($expense,$query,$data) {
            if ($expense) {
                \App\Models\User::whereKey($data['saisi_par'])->lockForUpdate()->firstOrFail();
                $pending = \App\Services\FinanceControl::submit($data);
                if ($pending) return $pending;
            }
            return $query->firstOrCreate(['reference_saisie' => $data['reference_saisie']], $data);
        });
        if ($entry instanceof \Illuminate\Http\JsonResponse) return $entry;
        abort_if($entry->annule_le || (clone $entry)->fill($data)->isDirty(), 409, 'Référence de saisie déjà utilisée.');
        return response()->json(['success' => true, 'data' => $entry], $entry->wasRecentlyCreated ? 201 : 200);
    }

    private function cancel(Request $request, $id, bool $expense)
    {
        $this->access($request, true);
        $data = $request->validate(['motif_annulation' => 'required|string|max:255']);
        return DB::transaction(function () use ($request, $id, $expense, $data) {
            $row = $this->scoped($request, $expense)->lockForUpdate()->findOrFail($id);
            abort_if(!$row->saisi_par || $row->annule_le, 409, 'Écriture automatique ou déjà annulée.');
            $row->annule_le = now();
            $row->annule_par = $request->user()->id;
            $row->motif_annulation = $data['motif_annulation'];
            $row->save();
            return ['success' => true, 'data' => $row];
        });
    }
}
