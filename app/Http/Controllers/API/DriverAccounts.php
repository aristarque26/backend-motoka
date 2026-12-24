<?php

namespace App\Http\Controllers\API;

use App\Models\Course;
use App\Models\Depense;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

trait DriverAccounts
{
    private function driverMovements($agency,$start,$end,$branches,$move): void
    {
        $entries = DB::table('reglements_chauffeurs')->where('Idagence',$agency)
            ->whereIn('Idsuccursale',$branches)->where('operation','!=','deja_percu')->where('created_at','>=',$start)->where('created_at','<',$end);
        foreach ($entries->cursor() as $entry) {
            $move($entry->Idsuccursale,$entry->agent,'especes',$entry->operation,(int)$entry->centimes);
        }
    }

    private function driverScope(Request $r, bool $write): array
    {
        [$agency,$branch] = $this->scope($r,$write);
        abort_unless($branch && $r->devise === 'CDF',422,'Choisissez une succursale et la devise CDF.');
        $this->assertTransferDay($r);
        $drivers = Course::where('Idagence',$agency)->where('Idsuccursale',$branch)
            ->where('statut_enum','!=','annulee')->select('Idchauffeur');
        $list = DB::table('chauffeurs')->where('Idagence',$agency)->where(function ($q) use ($branch,$drivers) {
                $q->whereIn('Idchauffeur',$drivers)->orWhereIn('Idchauffeur',
                    DB::table('reglements_chauffeurs')->where('Idsuccursale',$branch)->select('Idchauffeur'));
            })
            ->orderBy('nomChauffeur')->get(['Idchauffeur','nomChauffeur','type_contrat']);
        if ($write || $r->has('Idchauffeur')) {
            $r->validate(['Idchauffeur'=>'required|integer|min:1']);
            abort_unless($list->contains('Idchauffeur',$r->integer('Idchauffeur')),404);
        }
        return [$agency,$branch,$list];
    }

    private function driverBalance(array $scope): array
    {
        $trips = Course::where($scope)->where('statut_enum','termine');
        $stats = (clone $trips)->selectRaw('COUNT(*) AS nombre, SUM(PrixReel) AS brut,
            SUM(montant_chauffeur) AS part, SUM(commission_salarie) AS commission')->first();
        $expenses = Depense::where('Idagence',$scope['Idagence'])->where('Idsuccursale',$scope['Idsuccursale'])
            ->whereNull('annule_le')->where('devise','CDF')->whereIn('Idcource',$trips->select('Idcource'))->sum('Montant');
        $sums = DB::table('reglements_chauffeurs')->where($scope)->groupBy('operation')
            ->selectRaw('operation, SUM(centimes) AS montant')->pluck('montant','operation');
        $result = ['courses'=>(int)$stats->nombre,'brut'=>(int)round($stats->brut*100),
            'part'=>(int)round($stats->part*100),'commission'=>(int)round($stats->commission*100),
            'depenses'=>(int)round($expenses*100)];
        foreach (['avance','versement','restitution','deja_percu'] as $key) $result[$key] = (int)($sums[$key] ?? 0);
        $due = $result['part'] + $result['commission'];
        $result['marge'] = $result['brut'] - $due - $result['depenses'];
        $result['solde'] = $result['part'] - $result['deja_percu'] - $result['avance'] - $result['versement'] + $result['restitution'];
        return $result;
    }

    public function driverAccounts(Request $r)
    {
        [$agency,$branch,$list] = $this->driverScope($r,false);
        $data = ['chauffeurs'=>$list];
        if ($r->has('Idchauffeur')) {
            $scope = ['Idagence'=>$agency,'Idsuccursale'=>$branch,'Idchauffeur'=>$r->integer('Idchauffeur')];
            $data['bilan'] = $this->driverBalance($scope);
            $data['historique'] = DB::table('reglements_chauffeurs')->where($scope)
                ->latest('id')->paginate(10,['id','operation','centimes','motif','created_at','agent']);
        }
        return ['data'=>$data];
    }

    public function payDriver(Request $r)
    {
        $in = $r->validate(['operation'=>'required|in:avance,versement,restitution,deja_percu',
            'centimes'=>'required|integer|min:1|max:999999999999999','solde'=>'required|integer',
            'reference'=>'required|string|min:8|max:64','motif'=>'required|string|min:3|max:255']);
        return DB::transaction(function () use ($r,$in) {
            [$agency,$branch,$list] = $this->driverScope($r,true);
            $driver = $list->firstWhere('Idchauffeur',$r->integer('Idchauffeur'));
            abort_if($in['operation'] === 'avance' && $driver->type_contrat !== 'adherent',409,
                'Les avances sur part de course sont réservées aux adhérents.');
            $scope = ['Idagence'=>$agency,'Idsuccursale'=>$branch,'Idchauffeur'=>$r->integer('Idchauffeur')];
            $table = DB::table('reglements_chauffeurs');
            abort_if((clone $table)->where('Idsuccursale',$branch)->where('reference',$in['reference'])->exists(),
                409,'Référence déjà utilisée. Vérifiez l’historique.');
            $balance = $this->driverBalance($scope)['solde'];
            abort_if($balance != $in['solde'],409,'Solde modifié. Actualisez le compte.');
            $amount = (int)$in['centimes'];
            if ($in['operation'] === 'deja_percu') {
                abort_if($amount > $balance,409,'Le montant dépasse la part disponible.');
            } elseif ($in['operation'] === 'restitution') {
                abort_if($amount > -$balance,409,'Le montant dépasse la somme à récupérer.');
                $this->openDesk($r,$branch);
            } else {
                abort_if($in['operation'] === 'versement' && $amount > $balance,409,'Le montant dépasse la rémunération due.');
                abort_if($in['operation'] === 'avance' && $balance > 0,409,'Réglez la rémunération due avant une avance.');
                $this->debit($r,$agency,$branch,$amount);
            }
            unset($in['solde']);
            $id = $table->insertGetId($scope + $in + ['agent'=>$r->user()->id,'created_at'=>now()]);
            \App\Services\FinanceControl::log($agency,$branch,'CDF','Chauffeur · '.$in['operation'],
                'Chauffeur #'.$driver->Idchauffeur." · Règlement #$id",$amount,$in['motif']);
            return response()->json(['data'=>['id'=>$id]],201);
        });
    }
}
