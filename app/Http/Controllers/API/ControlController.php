<?php
namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Depense;
use App\Models\User;
use App\Services\FinanceControl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ControlController extends Controller
{
    use FinanceScope;

    private function context(Request $r,bool $write=false): array
    {
        $this->access($r);
        $r->validate(['devise'=>'required|in:CDF,USD','Idagence'=>'sometimes|integer|min:1',
            'motif'=>$write?'required|string|min:3|max:255':'sometimes|string']);
        $actor = $r->user();
        $root = $actor->role_enum === 'superAdmin';
        $agency = $root ? $r->integer('Idagence') : $actor->Idagence;
        abort_unless($agency,422,'Sélectionnez une agence.');
        abort_if($r->filled('Idagence') && $r->Idagence != $agency,403);
        $central = $root || ($actor->role_enum === 'adminAgence' && !$actor->Idsuccursale);
        abort_if($write && !$central,403);
        $scope = ['Idagence'=>$agency,'devise'=>$r->devise];
        if (!$central) $scope['Idsuccursale'] = $actor->Idsuccursale;
        return [$scope,$central];
    }

    public function index(Request $r)
    {
        [$scope,$central] = $this->context($r);
        $r->validate(['vue'=>'required|in:journal,alertes,attente,plafonds','page'=>'sometimes|integer|min:1']);
        $agency = $scope['Idagence'];
        if ($r->vue==='plafonds') {
            abort_unless($central,403);
            $limits = DB::table('plafonds_depenses')->where($scope)->pluck('centimes','agent');
            $rows = User::where('Idagence',$agency)->where('est_actif',true)
                ->whereIn('role_enum',['adminSuccursale','chauffeur'])->orderBy('name')->orderBy('id')
                ->paginate(15,['id','name','role_enum','Idsuccursale'])->through(fn ($u)=>[
                    'id'=>$u->id,'nom'=>$u->name,'role'=>$u->role_enum,'branche'=>$u->Idsuccursale,
                    'centimes'=>$limits[$u->id] ?? null]);
        } else {
            $pending = $r->vue==='attente';
            $query = DB::table($pending?'demandes_depenses':'journal_financier')->where($scope);
            if ($pending) $query->where('etat','attente');
            if ($r->vue==='alertes') $query->where('alerte',true);
            $rows = $query->latest('id')->paginate(15);
            $names = User::whereIn('id',$rows->pluck('agent'))->pluck('name','id');
            $rows->through(function ($row) use ($names,$pending) {
                if ($pending) {
                    $data = json_decode($row->saisie,true);
                    $row->libelle = $data['Libelle'];
                    $row->centimes = (int)round($data['Montant']*100);
                    $row->motif = $data['Date_Depense'].' · '.$data['typeDepense_ENUM'].' · '.$data['mode_paiement_Enum'];
                    if (!empty($data['Idcource'])) $row->motif .= ' · Course #'.$data['Idcource'];
                    unset($row->saisie,$row->reference);
                }
                $row->nom = $names[$row->agent] ?? ($row->agent ? 'Agent #'.$row->agent : 'Automatique');
                $row->branche = $row->Idsuccursale;
                return $row;
            });
        }
        return ['data'=>['central'=>$central,'lignes'=>$rows]];
    }

    public function limit(Request $r)
    {
        [$scope] = $this->context($r,true);
        $r->validate(['agent'=>'required|integer','centimes'=>'present|nullable|integer|min:0|max:99999999999999',
            'avant'=>'present|nullable|integer|min:0']);
        return DB::transaction(function () use ($scope,$r) {
            $agent = User::where('Idagence',$scope['Idagence'])->whereIn('role_enum',['adminSuccursale','chauffeur'])
                ->where('est_actif',true)->lockForUpdate()->findOrFail($r->agent);
            $keys = $scope+['agent'=>$agent->id];
            $query = DB::table('plafonds_depenses')->where($keys);
            $old = $query->value('centimes');
            abort_if($old !== ($r->avant===null ? null : (int)$r->avant),409,'Plafond modifié. Actualisez la liste.');
            if ($r->centimes===null) $query->delete();
            else DB::table('plafonds_depenses')->updateOrInsert($keys,['centimes'=>$r->centimes]);
            $before = $old === null ? 'libre' : number_format($old/100,2,',',' ').' '.$r->devise;
            FinanceControl::log($scope['Idagence'],$agent->Idsuccursale,$r->devise,
                $r->centimes===null?'Plafond retiré':'Plafond fixé',"{$agent->name} #{$agent->id} · Avant : $before",
                $r->centimes,$r->motif);
            return ['success'=>true];
        });
    }

    public function decide(Request $r,int $id)
    {
        [$scope] = $this->context($r,true);
        $r->validate(['decision'=>'required|in:approuve,refuse']);
        return DB::transaction(function () use ($scope,$r,$id) {
            $query = DB::table('demandes_depenses')->where($scope)->where('id',$id);
            $row = $query->lockForUpdate()->first();
            abort_unless($row,404);
            abort_if($row->agent == $r->user()->id,403);
            abort_if($row->etat!=='attente',409,'Cette demande a déjà été traitée.');
            $data = json_decode($row->saisie,true);
            $accept = $r->decision==='approuve';
            if ($accept) {
                $owner = User::where('Idagence',$row->Idagence)->where('est_actif',true)->find($row->agent);
                abort_unless($owner && in_array($owner->role_enum,['chauffeur','adminSuccursale']) &&
                    (!$owner->Idsuccursale || $owner->Idsuccursale==$row->Idsuccursale),409,'Affectation modifiée. Refusez cette demande.');
                if (!empty($data['Idcource'])) {
                    $trip = \App\Models\Course::where('Idagence',$row->Idagence)->where('Idsuccursale',$row->Idsuccursale)
                        ->where('statut_enum','!=','annulee')->find($data['Idcource']);
                    abort_unless($trip && ($owner->role_enum!=='chauffeur' || $owner->chauffeur?->Idchauffeur==$trip->Idchauffeur),
                        409,'Course ou affectation modifiée.');
                }
                if (!empty($data['Idvehicule'])) {
                    abort_unless(\App\Models\Vehicule::where('Idagence',$row->Idagence)->whereKey($data['Idvehicule'])->exists(),
                        409,'Véhicule indisponible.');
                }
                $entry = Depense::create($data);
            }
            $query->update(['etat'=>$r->decision]);
            $label = $accept?'Dépense approuvée':'Dépense refusée';
            FinanceControl::log($row->Idagence,$row->Idsuccursale,$row->devise,$label,
                "Demande #$id · ".$data['Libelle'].($accept?' · Dépense #'.$entry->getKey():''),
                (int)round($data['Montant']*100),$r->motif);
            \App\Services\Inbox::approval($row->Idagence,$id,$row->agent,$label,$row->devise);
            return ['success'=>true];
        });
    }
}
