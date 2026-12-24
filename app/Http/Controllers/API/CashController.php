<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\CashDay;
use App\Models\Course;
use App\Models\Passager;
use App\Models\Succursale;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CashController extends Controller
{
    use FinanceScope, CashTransfers, DriverAccounts, DueAccounts;

    private const ZONE = 'Africa/Lubumbashi';
    private const FIELDS = ['avance','versement','restitution','envoyes','recus','retours','colis','colis_rembourses','billets','rembourses','autres','depenses','especes','attendu','creances','agence','chauffeur','fond','theorique'];

    private function scope(Request $r, bool $write = false): array
    {
        $this->access($r);
        $user = $r->user();
        $root = $user->role_enum === 'superAdmin';
        $r->validate([
            'Idagence' => ($root ? 'required' : 'sometimes').'|integer|min:1',
            'Idsuccursale' => 'sometimes|integer|min:1',
            'devise' => 'required|in:CDF,USD',
            'jour' => 'required|date_format:Y-m-d|before_or_equal:'.now(self::ZONE)->toDateString(),
        ]);
        $agency = $root ? $r->integer('Idagence') : $user->Idagence;
        $branch = (!$root && $user->Idsuccursale) ? $user->Idsuccursale : $r->integer('Idsuccursale');
        abort_if(($r->filled('Idagence') && $r->Idagence != $agency) ||
            ($r->filled('Idsuccursale') && $r->Idsuccursale != $branch), 403);
        abort_if($write && !$branch, 422, 'Sélectionnez une succursale.');
        $q = Succursale::where('Idagence', $agency)->when($branch, fn ($q) => $q->whereKey($branch));
        if ($write) $q->lockForUpdate();
        $names = $q->pluck('nom', 'Idsuccursale')->all();
        abort_if($branch && !$names, 404);
        if (!$branch) $names[0] = 'Sans succursale';
        return [$agency, $branch, $names];
    }

    private function report(Request $r, int $agency, int $branch, array $names): array
    {
        $start = Carbon::parse($r->jour, self::ZONE)->startOfDay()->utc();
        $end = $start->copy()->addDay();
        $sessions = CashDay::whereIn('Idsuccursale', array_keys($names))
            ->where('jour', $r->jour)->where('devise', $r->devise)->get()->keyBy('Idsuccursale');
        $zero = array_fill_keys(self::FIELDS, 0);
        $rows = [];
        foreach ($names as $id => $name) {
            $rows[$id] = $zero + ['id'=>$id, 'nom'=>$name, 'agents'=>[], 'modes'=>[], 'impayes'=>[]];
            $rows[$id]['fond'] = $sessions->get($id)?->fond ?? 0;
        }
        $move = function ($id, $agent, $mode, $key, $amount) use (&$rows) {
            $id = $id ?: 0;
            if (!isset($rows[$id])) return;
            $agent = $agent ?: 0;
            $mode = $mode ?: 'inconnu';
            $row = &$rows[$id];
            $row[$key] += $amount;
            $net = in_array($key, ['avance','versement','rembourses','colis_rembourses','depenses','envoyes']) ? -$amount : $amount;
            $row['modes'][$mode] = ($row['modes'][$mode] ?? 0) + $net;
            if ($mode === 'especes') $row['especes'] += $net;
            $row['agents'][$agent] ??= ['id'=>$agent, 'entrees'=>0, 'sorties'=>0];
            $row['agents'][$agent][$net < 0 ? 'sorties' : 'entrees'] += abs($net);
        };
        if ($r->devise === 'CDF') $this->driverMovements($agency,$start,$end,array_keys($names),$move);
        $this->transferMovements($agency,$r->devise,$start,$end,array_keys($names),$move);
        $parcels = DB::table('reglements_colis')->whereIn('Idsuccursale',array_keys($names))
            ->where('devise',$r->devise)->where('created_at','>=',$start)->where('created_at','<',$end);
        foreach ($parcels->cursor() as $p) {
            $move($p->Idsuccursale,$p->agent_id,$p->mode,$p->nature === 'paiement' ? 'colis' : 'colis_rembourses',$p->centimes);
        }
        $courses = Course::where('Idagence', $agency)->when($branch, fn ($q) => $q->where('Idsuccursale', $branch));
        $ticketed = Passager::whereNotNull('tarif_unitaire')->whereNotNull('billet')->whereNull('annule_le');
        if ($r->devise === 'CDF') {
            $payments = DB::table('reglements_billets as p')->join('passagers as b','b.Idpassager','=','p.Idpassager')
                ->where('b.Idagence', $agency)->when($branch, fn ($q) => $q->where('p.Idsuccursale',$branch))
                ->where('p.created_at','>=',$start)->where('p.created_at','<',$end)->select('p.*')->cursor();
            foreach ($payments as $p) {
                $move($p->Idsuccursale,$p->agent_id,$p->mode,$p->nature === 'paiement' ? 'billets' : 'rembourses',$p->centimes);
            }
            // Les créances suivent le jour de départ, les encaissements leur date réelle.
            $due = (clone $courses)->where('statut_enum','!=','annulee')
                ->whereRaw('COALESCE(depart_confirme_le, departureTime, created_at) >= ?', [$start])
                ->whereRaw('COALESCE(depart_confirme_le, departureTime, created_at) < ?', [$end])
                ->with(['passagers'=>fn ($q) => $q->whereNull('annule_le')->whereNotNull('billet')->whereNotNull('tarif_unitaire')])->get();
            foreach ($due as $trip) {
                $id = $trip->Idsuccursale ?: 0;
                foreach ($trip->passagers as $booking) {
                    $unit = (int) round($booking->tarif_unitaire * 100);
                    $rows[$id]['attendu'] += $unit * $booking->nombre_sieges;
                    foreach ($booking->voyageurs as $person) {
                        $remaining = $unit - $person->paye_centimes;
                        if ($remaining <= 0) continue;
                        $rows[$id]['creances'] += $remaining;
                        $rows[$id]['impayes'][] = ['course'=>$trip->getKey(), 'nom'=>$person->nom,
                            'siege'=>$person->siege, 'reste'=>$remaining];
                    }
                }
            }
            foreach ((clone $courses)->where('statut_enum','termine')->where('terminee_le','>=',$start)
                ->where('terminee_le','<',$end)->cursor() as $trip) {
                $id = $trip->Idsuccursale ?: 0;
                $rows[$id]['agence'] += (int) round($trip->montant_agence * 100);
                $rows[$id]['chauffeur'] += (int) round($trip->montant_chauffeur * 100);
            }
        }
        foreach ([false,true] as $expense) {
            $date = $expense ? 'Date_Depense' : 'Date_Paiement';
            $query = $this->scoped($r,$expense)->where('Idagence',$agency)->whereNull('annule_le')
                ->when($branch, fn ($q) => $q->where('Idsuccursale',$branch))->where('devise',$r->devise)
                ->where($date,'>=',$start)->where($date,'<',$end);
            if (!$expense) $query->where('ventilation',false);
            if (!$expense && $r->devise === 'CDF') {
                // La ventilation de fin de course ne représente pas un autre paiement du colis.
                $tracked = DB::table('courses_colis as link')->join('colis as c','c.Idcolis','=','link.Idcolis')
                    ->whereNotNull('c.payeur')->select('link.Idcource');
                $query->where(fn ($q) => $q->whereNull('Idcource')->orWhereNotNull('saisi_par')
                    ->orWhereNull('description')->orWhere('description','not like','Part agence%')
                    ->orWhereNotIn('Idcource',$tracked));
                // La part agence des courses à billets est une ventilation, pas un nouvel encaissement.
                $query->where(fn ($q) => $q->whereNull('Idcource')->orWhereNotNull('saisi_par')
                    ->orWhere('Type_Transaction_Enum','!=','course')
                    ->orWhereNotIn('Idcource', $ticketed->select('Idcource')));
            }
            foreach ($query->cursor() as $entry) {
                $move($entry->Idsuccursale,$entry->saisi_par,$entry->mode_paiement_Enum,
                    $expense ? 'depenses' : 'autres', (int) round(($expense ? $entry->Montant : $entry->montant)*100));
            }
        }
        $agents = User::whereIn('id', collect($rows)->flatMap(fn ($row) => array_keys($row['agents'])))->pluck('name','id');
        $total = $zero;
        foreach ($rows as $id => &$row) {
            $session = $sessions->get($id);
            $row['theorique'] = $row['fond'] + $row['especes'];
            foreach ($row['agents'] as $key => &$agent) {
                $agent['nom'] = $key ? ($agents[$key] ?? "Agent #$key") : 'Automatique / non attribué';
            }
            unset($agent);
            $row['agents'] = array_values($row['agents']);
            if ($session?->bilan) $row = $session->bilan + $zero;
            $row['session'] = $session?->makeHidden('bilan');
            foreach (self::FIELDS as $key) $total[$key] += $row[$key];
        }
        unset($row);
        return ['total'=>$total,'succursales'=>array_values($rows)];
    }

    public function index(Request $r)
    {
        return response()->json(['data'=>$this->report($r, ...$this->scope($r))])->header('Cache-Control','private, no-store');
    }

    public function history(Request $r)
    {
        [$agency, $branch, $names] = $this->scope($r);
        $r->validate(['page' => 'sometimes|integer|min:1']);
        $sessions = CashDay::whereIn('Idsuccursale', array_filter(array_keys($names)))
            ->where('devise', $r->devise)->where('jour', '<=', $r->jour)
            ->whereNotNull('ferme_le')->orderByDesc('jour')->orderByDesc('id')
            ->paginate(15, ['id','Idsuccursale','jour','devise','compte','ecart','ferme_le'])
            ->through(fn ($row) => ['nom' => $names[$row->Idsuccursale]] + $row->toArray());
        return response()->json(['data'=>$sessions])->header('Cache-Control','private, no-store');
    }

    public function change(Request $r)
    {
        $r->validate(['action'=>'required|in:ouvrir,fermer', 'centimes'=>'required|integer|min:0|max:999999999999999',
            'theorique'=>'required_if:action,fermer|integer', 'motif'=>'nullable|string|max:255']);
        return DB::transaction(function () use ($r) {
            [$agency,$branch,$names] = $this->scope($r,true);
            $key = ['Idsuccursale'=>$branch, 'jour'=>$r->jour, 'devise'=>$r->devise];
            $session = CashDay::where($key)->lockForUpdate()->first();
            if ($r->action === 'ouvrir') {
                abort_if($session,409,'Caisse déjà ouverte ou clôturée.');
                abort_if($r->jour !== now(self::ZONE)->toDateString(),422,'Ouverture uniquement pour le jour courant.');
                CashDay::create($key + ['fond'=>$r->integer('centimes'),'ouvert_par'=>$r->user()->id,'ouvert_le'=>now()]);
            } else {
                abort_if(!$session || $session->ferme_le,409,'Caisse non ouverte ou déjà clôturée.');
                $snapshot = $this->report($r,$agency,$branch,$names)['succursales'][0];
                unset($snapshot['session']);
                abort_if($snapshot['theorique'] !== $r->integer('theorique'),409,'Solde modifié. Actualisez le bilan.');
                $delta = $r->integer('centimes') - $snapshot['theorique'];
                abort_if($delta && !$r->filled('motif'),422,'Justifiez l’écart de caisse.');
                $session->update(['compte'=>$r->integer('centimes'),'ecart'=>$delta,'motif'=>$r->motif,
                    'ferme_le'=>now(),'ferme_par'=>$r->user()->id,'bilan'=>$snapshot]);
            }
            \App\Services\FinanceControl::log($agency,$branch,$r->devise,$r->action==='ouvrir'?'Ouverture de caisse':'Clôture de caisse',
                $r->jour.(isset($delta)?' · Écart '.number_format($delta/100,2,',',' '):''),$r->integer('centimes'),$r->motif);
            return ['success'=>true];
        });
    }
}
