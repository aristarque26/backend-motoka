<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\ReglementBillet;
use App\Models\Passager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PassagerController extends Controller
{
    use \App\Services\AllocatesSeats;

    public function courses(Request $request)
    {
        $actor = $request->user();
        abort_unless(in_array($actor->role_enum, ['superAdmin', 'adminAgence', 'adminSuccursale', 'dispatcher']), 403);
        $query = Course::query();
        if ($actor->role_enum !== 'superAdmin') {
            abort_unless($actor->Idagence, 403);
            abort_if($actor->role_enum === 'adminSuccursale' && !$actor->Idsuccursale, 403);
            $query->where('Idagence', $actor->Idagence);
            if ($actor->Idsuccursale) {
                $query->where('Idsuccursale', $actor->Idsuccursale);
            }
        }
        return $query;
    }

    public function visible(Request $request)
    {
        return Passager::whereIn('Idcource', $this->courses($request)->select('Idcource'));
    }

    public function index(Request $request)
    {
        $query = $this->visible($request)->with('course', 'colis')->latest('Idpassager');
        if ($request->filled('Idcource')) {
            $query->where('Idcource', $request->integer('Idcource'));
        }
        return ['success' => true, 'data' => $request->has('page') ? $query->paginate(20) : $query->get()];
    }

    public function show(Request $request, $id)
    {
        return ['success' => true, 'data' => $this->visible($request)->with('course', 'colis')->findOrFail($id)];
    }

    private function open(Course $course): void
    {
        abort_if($course->type_course === 'colis', 422, 'Cette course transporte uniquement des colis.');
        abort_unless($course->statut_enum === 'en_attente', 409, 'Les réservations sont closes.');
    }

    public function payments(Request $request, int $id)
    {
        $row = $this->visible($request)->findOrFail($id);
        return response()->json(['data' => ReglementBillet::where('Idpassager', $row->getKey())
            ->latest('id')->get()])->header('Cache-Control', 'private, no-store');
    }

    private function issueTickets(Course $course, Passager $row): void
    {
        \App\Services\SalesRules::check($course,$row->conditions_vente,'embarquement');
        $row->echeance_le = null;
        $this->seats($course, $row->nombre_sieges, $row->getKey());
        foreach ($row->voyageurs as $person) {
            $person->billet ??= 'MTK-'.strtoupper(bin2hex(random_bytes(8)));
            $person->save();
        }
        if (!$row->billet && $row->avantage) {
            $row->avantage = $row->avantage + ['emis_le'=>now()->toDateTimeString()];
        }
        $row->billet = $row->voyageurs->firstOrFail()->billet;
    }

    public function pay(Request $request, int $id)
    {
        $booking = $this->visible($request)->findOrFail($id);
        $in = $request->validate([
            'reference' => 'required|string|max:64',
            'nature' => 'required|in:paiement,remboursement',
            'mode' => 'required|in:especes,carte_bancaire,m_pesa,orange_money,airtel_money',
            'centimes' => 'required|integer|min:1|max:999999999999999',
            'voyageur_id' => 'nullable|integer|min:1',
            'motif' => 'required_if:nature,remboursement|nullable|string|max:255',
        ]);
        $request->validate(['paye_avant'=>'sometimes|integer|min:0','dernier_recu'=>'sometimes|integer|min:0',
            'total_attendu'=>'sometimes|integer|min:0']);
        $refund = $in['nature'] === 'remboursement';
        abort_if($refund && $request->user()->role_enum === 'dispatcher', 403);
        return DB::transaction(function () use ($request, $booking, $id, $in, $refund) {
            if ($booking->traveller_id) \App\Models\Traveller::lockForUpdate()->findOrFail($booking->traveller_id);
            $course = $this->courses($request)->lockForUpdate()->findOrFail($booking->Idcource);
            $row = $course->passagers()->lockForUpdate()->findOrFail($id);
            $operatorCancellation = $refund && $request->boolean('annulation_agence');
            if ($operatorCancellation) {
                abort_unless(in_array($request->user()->role_enum,['superAdmin','adminAgence'],true),403);
                $request->validate(['motif'=>'required|string|min:3|max:220']);
                $in['motif'] = 'Annulation par l’agence · '.$in['motif'];
            }
            $fields = $in + ['agent_id' => $request->user()->id, 'voyageur_id' => null, 'motif' => null];
            $prior = ReglementBillet::where('Idpassager', $id)->where('reference', $in['reference'])->first();
            if ($prior) {
                abort_if((clone $prior)->fill($fields)->isDirty(), 409, 'Référence déjà utilisée.');
                return ['data' => $prior];
            }
            \App\Services\PaymentLedger::ticket($request,$row);
            if ($operatorCancellation) {
                abort_unless($course->statut_enum==='en_attente' && !$course->depart_signale_le &&
                    !$course->depart_confirme_le && !$row->voyageurs()->whereNotNull('embarque_le')->exists(),
                    409,'Ce remboursement exige une course sans départ et un dossier sans embarquement.');
            } elseif ($refund && $course->statut_enum!=='annulee') {
                \App\Services\SalesRules::check($course,$row->conditions_vente,'annulation');
            }
            if ($request->boolean('guichet')) {
                $this->open($course);
                abort_if(!$row->au_guichet || $row->billet || $row->annule_le || $row->tarif_paye > 0 ||
                    !$row->echeance_le?->isFuture() || $course->depart_signale_le,409,
                    'Réservation expirée, annulée ou déjà traitée.');
                $total = (int)round($row->tarif_unitaire * 100) * $row->nombre_sieges;
                abort_if($request->has('total_attendu') && $request->integer('total_attendu')!==$total,
                    409,'Tarif modifié. Actualisez la réservation avant encaissement.');
                $percent = $row->conditions_vente['acompte'] ?? 100;
                $minimum = intdiv($total*$percent+99,100);
                abort_if($refund || $fields['voyageur_id'] || $in['mode'] !== 'especes' ||
                    (int)$in['centimes'] < $minimum || (int)$in['centimes'] > $total,422,
                    "Confirmez au moins $percent % du tarif en espèces, sans dépasser le total.");
                $this->issueTickets($course,$row);
            }
            abort_if(!$row->billet || $row->tarif_unitaire === null || $row->devise !== 'CDF'
                || $row->annule_le || $course->statut_enum === 'annulee', 409, 'Billet non encaissable.');
            $people = $row->voyageurs;
            if ($fields['voyageur_id']) {
                $people = $people->where('id', $fields['voyageur_id']);
                abort_if($people->isEmpty(), 422, 'Voyageur étranger à cette réservation.');
            }
            $unit = (int) round($row->tarif_unitaire * 100);
            $left = (int) $in['centimes'];
            $parts = [];
            // Les avances collectives suivent le manifeste, les remboursements l’ordre inverse.
            foreach (($refund ? $people->reverse() : $people) as $person) {
                $available = $refund ? $person->paye_centimes : $unit - $person->paye_centimes;
                $amount = min($available, $left);
                if ($amount <= 0) continue;
                $person->paye_centimes += $refund ? -$amount : $amount;
                $person->save();
                $parts[] = ['id' => $person->id, 'billet' => $person->billet, 'siege' => $person->siege,
                    'centimes' => $amount, 'solde_centimes' => $unit - $person->paye_centimes];
                $left -= $amount;
                if (!$left) break;
            }
            abort_if($left > 0, 409, $refund ? 'Remboursement supérieur au montant payé.' : 'Montant supérieur au solde dû.');
            $net = $row->voyageurs->sum('paye_centimes');
            $row->tarif_paye = intdiv($net, 100).'.'.str_pad((string) ($net % 100), 2, '0', STR_PAD_LEFT);
            $row->save();
            $receipt = ReglementBillet::create($fields + ['Idpassager' => $id,
                'Idsuccursale' => $course->Idsuccursale, 'created_at' => now(), 'repartition' => $parts]);
            \App\Services\FinanceControl::log($course->Idagence,$course->Idsuccursale,$row->devise,'Billet · '.$in['nature'],
                "Réservation #$id · Reçu #".$receipt->getKey(),$in['centimes'],$in['motif']??null);
            return response()->json(['data' => $receipt], 201);
        });
    }

    public function board(Request $request, int $id)
    {
        $code = $request->validate(['billet' => 'required|string|max:100'])['billet'];
        return DB::transaction(function () use ($request, $id, $code) {
            $course = $this->courses($request)->lockForUpdate()->findOrFail($id);
            $this->open($course);
            $row = $course->passagers()->whereNull('annule_le')
                ->whereHas('voyageurs', fn ($q) => $q->where('billet', $code))->lockForUpdate()->first();
            abort_unless($row, 422, 'Billet invalide ou annulé pour cette course.');
            \App\Services\SalesRules::check($course,$row->conditions_vente,'embarquement');
            $person = $row->voyageurs()->where('billet', $code)->lockForUpdate()->firstOrFail();
            abort_unless($person->nom, 422, 'Complétez le nom du voyageur avant le contrôle.');
            abort_if($person->embarque_le, 409, 'Ce voyageur a déjà embarqué.');
            if ($request->has('solde_confirme') && $row->tarif_unitaire !== null) {
                $request->validate(['solde_confirme' => 'required|integer|min:0']);
                $due = (int) round($row->tarif_unitaire * 100) - $person->paye_centimes;
                abort_if($request->integer('solde_confirme') !== $due, 409,
                    'Le solde a changé. Vérifiez le montant avant de confirmer.');
            }
            $person->embarque_le = now();
            $person->save();
            if (!$row->voyageurs()->whereNull('embarque_le')->exists()) {
                $row->embarque_le = $person->embarque_le;
                $row->save();
            }
            return ['data' => $row->load('voyageurs'), 'voyageur' => $person];
        });
    }

    private function names(Request $request, int $count, ?Passager $row = null): array
    {
        $names = $request->validate([
            'accompagnants' => 'sometimes|array|list|max:9999',
            'accompagnants.*' => 'required|string|max:255',
        ])['accompagnants'] ?? $row?->voyageurs->skip(1)->pluck('nom')->all() ?? [];
        abort_if(count($names) !== $count - 1 || in_array(null, $names, true), 422,
            'Indiquez le nom de chaque accompagnant.');
        return $names;
    }

    private function fields(Request $request, bool $create): array
    {
        $rule = $create ? 'required' : 'sometimes|required';
        return $request->validate([
            'sieges' => 'sometimes|array|list|min:1|max:10000',
            'sieges.*' => 'integer|min:1|distinct',
            'nomPassager' => "$rule|string|max:255",
            'telephone' => 'nullable|string|max:20',
            'nombre_sieges' => "$rule|integer|min:1|max:10000",
            'tarif_unitaire' => 'sometimes|required|numeric|decimal:0,2|min:0|max:999999999.99',
        ]);
    }

    public function store(Request $request)
    {
        $courses = $this->courses($request);
        $input = $request->validate([
            'Idcource' => 'required|integer', 'reference' => 'nullable|string|max:64',
            'tarif_paye' => 'required_without:tarif_unitaire|numeric|decimal:0,2|min:0|max:9999999999999.99',
            'devise' => 'sometimes|in:CDF,USD', 'colis' => 'nullable|array',
            'colis.*.Description' => 'required|string|max:50', 'colis.*.Poids' => 'required|numeric|gt:0',
            'colis.*.prix' => 'required|numeric|min:0|decimal:0,2',
        ]);
        $data = $this->fields($request, true);
        $booking = isset($data['tarif_unitaire']);
        $duration = $request->validate(['duree_minutes'=>'nullable|integer|in:15,30,60,120'])['duree_minutes'] ?? null;
        abort_if(!$booking && $duration, 422, 'Le délai est réservé aux réservations sans encaissement.');
        $data['duree_minutes'] = $duration ? (int)$duration : null;
        abort_if($booking && (isset($input['tarif_paye']) || !empty($input['colis']) ||
            ($input['devise'] ?? 'CDF') !== 'CDF'), 422, 'Réservez en CDF sans encaissement ni colis.');
        abort_if(!$booking && !empty($input['colis']) && empty($data['telephone']), 422, 'Téléphone requis pour les colis.');

        return DB::transaction(function () use ($courses, $input, $data, $booking, $request) {
            $course = $courses->lockForUpdate()->findOrFail($input['Idcource']);
            Passager::expireDue($course->getKey());
            if (isset($input['reference'])) {
                $existing = $course->passagers()->where('reference', $input['reference'])->first();
                if ($existing) {
                    abort_if(($request->has('accompagnants') && $this->names($request, $existing->nombre_sieges) !==
                        $existing->voyageurs->skip(1)->pluck('nom')->all()) || (clone $existing)->fill($data)->isDirty() || $existing->annule_le ||
                        ($existing->tarif_unitaire !== null) !== $booking, 409, 'Référence déjà utilisée.');
                    return response()->json(['success' => true, 'data' => $existing->load('colis')]);
                }
            }
            $this->open($course);
            $rules = \App\Services\SalesRules::current($course->Idagence,true);
            \App\Services\SalesRules::check($course,$rules,'embarquement');
            foreach ($input['colis']??[] as $parcel) \App\Services\SalesRules::parcel($rules,$parcel['Poids']);
            $otherMode = $course->passagers()->whereNull('annule_le');
            abort_if(($booking ? $otherMode->whereNull('tarif_unitaire') : $otherMode->whereNotNull('tarif_unitaire'))->exists(),
                409, 'Impossible de mélanger des paiements directs et des réservations sur la même course.');
            $data['sieges'] = $this->allocate($course, $data['nombre_sieges'], $data['sieges'] ?? null);
            if ($data['duree_minutes']) {
                $data['echeance_le'] = now()->addMinutes($data['duree_minutes']);
            }
            $passenger = $course->passagers()->create($data + [
                'reference' => $input['reference'] ?? null, 'Idagence' => $course->Idagence,
                'tarif_paye' => $input['tarif_paye'] ?? 0, 'devise' => $input['devise'] ?? 'CDF',
            ]);
            $passenger->conditions_vente=$rules;
            $passenger->save();
            $this->assign($passenger, $this->names($request, $passenger->nombre_sieges));
            if (!$booking) {
                $this->legacyPayment($course, $passenger, $input['colis'] ?? []);
            }
            return response()->json(['success' => true, 'data' => $passenger->load('colis', 'voyageurs')], 201);
        });
    }

    private function legacyPayment(Course $course, Passager $passenger, array $parcels): void
    {
        $record = function ($amount, $type) use ($course, $passenger) {
            if ($amount > 0 && $course->chauffeur->type_contrat === 'salarie') {
                $course->transactions()->create([
                    'montant' => $amount, 'devise' => $passenger->devise, 'mode_paiement_Enum' => 'especes',
                    'Type_Transaction_Enum' => $type, 'description' => 'Paiement passager '.$passenger->Idpassager,
                    'Date_Paiement' => now(), 'Idagence' => $course->Idagence, 'Idsuccursale' => $course->Idsuccursale,
                ]);
            }
        };
        $record($passenger->tarif_paye, 'course');
        foreach ($parcels as $item) {
            $parcel = $passenger->colis()->create([
                'nomExpediteur' => $passenger->nomPassager, 'TelephoneExpedit' => $passenger->telephone,
                'nomDestinateur' => $passenger->nomPassager, 'CodeColis' => 'PKG-'.strtoupper(bin2hex(random_bytes(6))),
                'statut_enum' => 'enregistre', 'Description' => $item['Description'], 'Poids' => $item['Poids'],
                'prix' => $item['prix'], 'devise' => $passenger->devise, 'Idagence' => $course->Idagence,
                'Idsuccursale' => $course->Idsuccursale, 'Idclient' => $course->Idclient,
            ]);
            $course->attachParcels([$parcel->getKey()]);
            $record($item['prix'], 'colis');
        }
    }

    private function change(Request $request, $id, string $action)
    {
        $passenger = $this->visible($request)->findOrFail($id);
        return DB::transaction(function () use ($request, $passenger, $action) {
            if ($passenger->traveller_id) \App\Models\Traveller::lockForUpdate()->findOrFail($passenger->traveller_id);
            $course = $this->courses($request)->lockForUpdate()->findOrFail($passenger->Idcource);
            Passager::expireDue($course->getKey());
            $row = $course->passagers()->lockForUpdate()->findOrFail($passenger->getKey());
            $this->open($course);
            if ($row->expire_le || (!$row->billet && !$row->annule_le && $row->echeance_le?->lte(now()) && $row->tarif_paye == 0)) {
                Passager::expireDue($course->getKey());
                return response()->json(['message'=>'Réservation expirée. Les sièges ont été libérés.'], 409);
            }
            abort_if($row->annule_le, 409, 'Réservation annulée.');
            abort_if($action === 'edit' && $row->au_guichet,409,'Cette réservation appartient au voyageur.');
            if ($action==='edit' || $action==='cancel') {
                \App\Services\SalesRules::check($course,$row->conditions_vente,$action==='edit'?'modification':'annulation');
            }
            if ($action === 'edit' && $row->billet && $row->voyageurs->contains('nom', null)
                && array_keys($request->all()) === ['accompagnants']) {
                $names = $this->names($request, $row->nombre_sieges);
                foreach ($row->voyageurs->skip(1)->values() as $i => $person) {
                    if ($person->nom === null) {
                        $person->update(['nom' => $names[$i]]);
                    }
                }
                return ['success' => true, 'data' => $row->load('voyageurs')];
            }
            if ($action === 'issue') {
                abort_if($row->au_guichet && !$row->billet && $row->tarif_unitaire > 0,409,
                    'Confirmez le règlement au guichet pour émettre les billets.');
                $this->issueTickets($course,$row);
            } else {
                abort_if($row->tarif_unitaire === null || $row->colis()->exists(), 409, 'Dossier avec paiement ou colis lié.');
                if ($action === 'cancel') {
                    abort_if($row->voyageurs()->whereNotNull('embarque_le')->exists(), 409, 'Ce passager a déjà embarqué.');
                    abort_if($row->tarif_paye > 0, 409, 'Remboursez le solde encaissé avant annulation.');
                    $row->annule_le = now();
                    $row->echeance_le = null;
                } else {
                    abort_if($row->billet, 409, 'Billet déjà émis.');
                    $fields = $this->fields($request, false);
                    $count = $fields['nombre_sieges'] ?? $row->nombre_sieges;
                    $fields['sieges'] = $this->allocate($course, $count,
                        $fields['sieges'] ?? ($count == $row->nombre_sieges ? $row->sieges : null), $row->getKey());
                    $names = $this->names($request, $count, $row);
                    $row->fill($fields);
                    $this->assign($row, $names);
                }
            }
            $row->save();
            return ['success' => true, 'data' => $row->load('voyageurs')];
        });
    }

    public function update(Request $request, $id)
    {
        return $this->change($request, $id, 'edit');
    }

    public function issue(Request $request, $id)
    {
        return $this->change($request, $id, 'issue');
    }

    public function destroy(Request $request, $id)
    {
        return $this->change($request, $id, 'cancel');
    }
}
