<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Succursale;
use App\Services\MonthlyBudget;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BudgetController extends Controller
{
    use FinanceScope;

    private function scope(Request $r, bool $write = false): array
    {
        $this->access($r);
        $user = $r->user();
        $r->validate(['Idagence'=>'sometimes|integer|min:1','Idsuccursale'=>'sometimes|integer|min:1',
            'mois'=>'required|date_format:Y-m','devise'=>'required|in:CDF,USD']);
        $root = $user->role_enum === 'superAdmin';
        $agency = $root ? $r->integer('Idagence') : $user->Idagence;
        $branch = !$root && $user->Idsuccursale ? $user->Idsuccursale : $r->integer('Idsuccursale');
        abort_unless($agency && $branch,422,'Sélectionnez une agence et une succursale.');
        abort_if(($r->filled('Idagence') && $r->Idagence != $agency) ||
            ($r->filled('Idsuccursale') && $r->Idsuccursale != $branch),403);
        $query = Succursale::where('Idagence',$agency)->whereKey($branch);
        if ($write) $query->lockForUpdate();
        $query->firstOrFail();
        return ['Idagence'=>$agency,'Idsuccursale'=>$branch,'devise'=>$r->devise,'mois'=>$r->mois];
    }

    public function index(Request $r)
    {
        if ($r->filled('id')) {
            $this->access($r);
            $r->validate(['id'=>'integer|min:1']);
            $row = DB::table('budgets_mensuels')->find($r->integer('id'));
            abort_unless($row,404);
            $r->merge(collect($row)->only(['Idagence','Idsuccursale','mois','devise'])->all());
        }
        $scope = $this->scope($r);
        return ['data'=>MonthlyBudget::report($scope,DB::table('budgets_mensuels')->where($scope)->first())];
    }

    public function save(Request $r)
    {
        return DB::transaction(function () use ($r) {
            $scope = $this->scope($r,true);
            abort_if($r->mois < now(MonthlyBudget::ZONE)->format('Y-m'),409,'Les mois passés sont en lecture seule.');
            $keys = implode(',',array_keys(MonthlyBudget::LABELS));
            $r->validate(['revision'=>'required|integer|min:0','postes'=>"required|array:$keys|required_array_keys:$keys",
                'postes.*'=>'required|integer|min:0|max:99999999999999']);
            $values = array_map('intval',$r->postes);
            abort_unless(array_sum($values)>0,422,'Prévoyez un montant positif sur au moins un poste.');
            $current = DB::table('budgets_mensuels')->where($scope)->first();
            abort_if(($current?->revision ?? 0) !== $r->integer('revision'),409,'Budget modifié. Actualisez avant de réessayer.');
            DB::table('budgets_mensuels')->updateOrInsert($scope,['postes'=>json_encode($values),
                'revision'=>$r->integer('revision')+1,'agent'=>$r->user()->id,'updated_at'=>now()]);
            \App\Services\FinanceControl::log($scope['Idagence'],$scope['Idsuccursale'],$r->devise,'Budget · révision '.($r->integer('revision')+1),
                $r->mois,array_sum($values),implode(' · ',array_map(fn ($k)=>MonthlyBudget::LABELS[$k].' '.number_format($values[$k]/100,2,',',' '),array_keys($values))));
            MonthlyBudget::refresh($scope);
            return ['data'=>MonthlyBudget::report($scope,DB::table('budgets_mensuels')->where($scope)->first())];
        });
    }
}
