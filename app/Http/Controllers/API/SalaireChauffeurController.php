<?php

namespace App\Http\Controllers\API;

use App\Services\RecordHistory;

use App\Http\Controllers\Controller;
use App\Services\Inbox;
use App\Models\Chauffeur;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SalaireChauffeurController extends Controller
{
    private function employee(Request $request, int $id, bool $lock = false): User
    {
        $actor = $request->user();
        abort_unless(in_array($actor->role_enum, ['adminAgence', 'superAdmin', 'adminSuccursale'], true), 403);
        $query = User::where('role_enum', 'chauffeur');
        if ($actor->role_enum !== 'superAdmin') {
            abort_unless($actor->Idagence, 403);
            $query->where('Idagence', $actor->Idagence);
            if ($actor->Idsuccursale) {
                $query->where('Idsuccursale', $actor->Idsuccursale);
            }
        }
        return $query->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
    }

    private function history(Request $request, User $account, bool $paidOnly = false)
    {
        $driver = $account->chauffeur;
        abort_if($driver && $driver->Idagence !== $account->Idagence, 403);
        if ($request->has('taille')) {
            $request->validate(['etat'=>'nullable|in:paid,pending', 'periode'=>'nullable|date_format:Y-m']);
            $query = \App\Models\SalaireChauffeur::where('Idchauffeur', $driver?->getKey() ?? 0)
                ->with('depense:IdDepense,IdSalaireChauffeur')->orderByDesc('Annee')->orderByDesc('Mois')->latest('IdSalaireChauffeur');
            if ($paidOnly || $request->etat === 'paid') $query->where('Statut_Salaire_ENUM','paye');
            if ($request->etat === 'pending') $query->where('Statut_Salaire_ENUM','!=','paye');
            if ($request->filled('periode')) {
                [$year,$month] = explode('-', $request->periode);
                $query->where('Annee', (int) $year)->where('Mois', (int) $month);
            }
            return RecordHistory::page($request, $query);
        }
        return ['data' => $driver?->salaires()->with('depense:IdDepense,IdSalaireChauffeur')
            ->when($paidOnly, fn ($q) => $q->where('Statut_Salaire_ENUM', 'paye'))
            ->orderByDesc('Annee')->orderByDesc('Mois')->get() ?? []];
    }

    public function index(Request $request, int $id)
    {
        return $this->history($request, $this->employee($request, $id));
    }

    public function mine(Request $request)
    {
        abort_unless($request->user()->role_enum === 'chauffeur', 403);
        return $this->history($request, $request->user(), true);
    }

    private function driver(User $account): Chauffeur
    {
        $driver = $account->chauffeur()->lockForUpdate()->first();
        abort_unless($driver && $driver->Idagence && $driver->Idagence === $account->Idagence, 422, 'Profil chauffeur incomplet.');
        abort_unless($driver->type_contrat === 'salarie', 422, 'Ce chauffeur est rémunéré par course.');
        return $driver;
    }

    private function amounts(Chauffeur $driver, array $data): array
    {
        $month = Carbon::create($data['Annee'], $data['Mois'], 1, 0, 0, 0, 'Africa/Lubumbashi');
        $end = $month->copy()->addMonth();
        abort_if($month->isFuture(), 422, 'Période future.');
        abort_if($driver->DateEmbauche && $driver->DateEmbauche->gte($end), 422, 'Période antérieure à l’embauche.');
        $stats = $driver->courses()->where('Idagence', $driver->Idagence)->where('statut_enum', 'termine')
            ->whereNotNull('commission_salarie')->where('terminee_le', '>=', $month->utc())->where('terminee_le', '<', $end->utc())
            ->selectRaw('COUNT(*) as nb, SUM(ROUND(montant_agence * 100)) as recettes, SUM(ROUND(commission_salarie * 100)) as primes')
            ->toBase()->first();
        $base = (int) round($driver->salaireBase * 100);
        $bonus = (int) round($data['Primes'] * 100);
        $deduction = (int) round($data['Deduction'] * 100);
        $commission = (int) $stats->primes;
        $net = $base + $commission + $bonus - $deduction;
        abort_if($net <= 0, 422, 'Le net à payer doit être positif.');
        return [
            'Mois' => (int) $data['Mois'], 'Annee' => (int) $data['Annee'],
            'Montant_base' => $base / 100, 'Commission' => $commission / 100,
            'Primes' => $bonus / 100, 'Deduction' => $deduction / 100,
            'nbre_courses' => (int) $stats->nb, 'revenu_course' => (int) $stats->recettes / 100,
            'Montant_total' => number_format($net / 100, 2, '.', ''),
        ];
    }

    public function prepare(Request $request, int $id)
    {
        $input = $request->validate([
            'Mois' => 'required|integer|between:1,12', 'Annee' => 'required|integer|between:1900,9999',
            'Primes' => 'required|numeric|decimal:0,2|between:0,999999999999.99',
            'Deduction' => 'required|numeric|decimal:0,2|between:0,999999999999.99',
            'revision' => 'sometimes|integer|min:1',
        ]);
        return DB::transaction(function () use ($request, $id, $input) {
            $driver = $this->driver($this->employee($request, $id, true));
            $slip = $driver->salaires()->where('Mois', $input['Mois'])->where('Annee', $input['Annee'])->lockForUpdate()->first();
            abort_if($slip && $slip->Statut_Salaire_ENUM === 'paye', 409, 'Ce mois est déjà payé.');
            abort_if(($input['revision'] ?? null) != $slip?->revision, 409, 'Fiche existante ou modifiée. Rechargez l’historique.');
            $slip ??= $driver->salaires()->make();
            $slip->fill($this->amounts($driver, $input));
            $slip->Statut_Salaire_ENUM = 'en_attente';
            $slip->prepare_par = $request->user()->id;
            $slip->revision = ($slip->revision ?? 0) + 1;
            $slip->save();
            return response()->json(['data' => $slip], $slip->wasRecentlyCreated ? 201 : 200);
        });
    }

    public function pay(Request $request, int $id, int $salary)
    {
        $data = $request->validate([
            'revision' => 'required|integer|min:1',
            'mode_paiement' => 'required|in:especes,carte_bancaire,m_pesa,orange_money,airtel_money',
        ]);
        return DB::transaction(function () use ($request, $id, $salary, $data) {
            $account = $this->employee($request, $id, true);
            $driver = $this->driver($account);
            $slip = $driver->salaires()->lockForUpdate()->findOrFail($salary);
            abort_if($slip->Statut_Salaire_ENUM === 'paye' || $slip->depense()->exists(), 409, 'Salaire déjà payé.');
            $fresh = $this->amounts($driver, $slip->getAttributes());
            abort_if($slip->revision != $data['revision'] || (clone $slip)->fill($fresh)->isDirty(),
                409, 'Les montants ont changé. Recalculez la fiche avant le paiement.');
            $slip->Statut_Salaire_ENUM = 'paye';
            $slip->Date_paiement = now();
            Inbox::salary($account, $slip->getKey(), $slip->Mois.'/'.$slip->Annee);
            $slip->paye_par = $request->user()->id;
            $slip->mode_paiement = $data['mode_paiement'];
            $slip->save();
            $slip->depense()->create([
                'Libelle' => mb_substr("Salaire $slip->Mois/$slip->Annee · $driver->nomChauffeur", 0, 50),
                'Montant' => $slip->Montant_total, 'typeDepense_ENUM' => 'salaire', 'devise' => 'CDF',
                'Date_Depense' => $slip->Date_paiement, 'mode_paiement_Enum' => $slip->mode_paiement,
                'Idagence' => $account->Idagence, 'Idsuccursale' => $account->Idsuccursale,
            ]);
            return ['data' => $slip->load('depense:IdDepense,IdSalaireChauffeur')];
        });
    }
}
