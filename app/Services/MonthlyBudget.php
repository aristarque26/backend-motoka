<?php

namespace App\Services;

use App\Models\Depense;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class MonthlyBudget
{
    public const ZONE = 'Africa/Lubumbashi';
    public const LABELS = ['carburant'=>'Carburant','maintenance'=>'Entretien','salaire'=>'Salaires',
        'assurance'=>'Assurance','taxe'=>'Taxes','autre'=>'Autres charges'];

    public static function report(array $scope, ?object $budget): array
    {
        $start = Carbon::parse($scope['mois'].'-01',self::ZONE)->startOfDay();
        $now = now(self::ZONE);
        $current = $now->format('Y-m') === $scope['mois'];
        $planned = $budget ? json_decode($budget->postes,true) : [];
        $spent = Depense::where('Idagence',$scope['Idagence'])->where('Idsuccursale',$scope['Idsuccursale'])
            ->where('devise',$scope['devise'])->whereNull('annule_le')
            ->where('Date_Depense','>=',$start->copy()->utc())->where('Date_Depense','<',$start->copy()->addMonth()->utc())
            ->selectRaw('typeDepense_ENUM, SUM(Montant) as montant')->groupBy('typeDepense_ENUM')
            ->pluck('montant','typeDepense_ENUM')->map(fn ($n)=>(int)round($n*100));
        $line = function ($limit,$actual) use ($current,$now) {
            $level = !$limit ? 0 : ($actual >= $limit ? 100 : ($actual*5 >= $limit*4 ? 80 : 0));
            return ['prevu'=>$limit,'depense'=>$actual,'reste'=>$limit-$actual,'seuil'=>$level,
                'projection'=>$current ? (int)round($actual*$now->daysInMonth/$now->day) : null];
        };
        $rows = [];
        foreach (self::LABELS as $key=>$label) {
            $rows[$key] = ['nom'=>$label] + $line($planned[$key] ?? 0,$spent[$key] ?? 0);
        }
        $name = DB::table('succursales')->where('Idsuccursale',$scope['Idsuccursale'])->value('nom');
        return $scope + ['succursale'=>$name,'id'=>$budget?->id,'revision'=>$budget?->revision ?? 0,'postes'=>$rows,
            'total'=>$line(array_sum($planned),$spent->sum())];
    }

    public static function refresh(array $scope): void
    {
        $budget = DB::table('budgets_mensuels')->where($scope)->lockForUpdate()->first();
        if (!$budget) return;
        $report = self::report($scope,$budget);
        $before = json_decode($budget->seuils ?? '{}',true);
        $levels = $changes = [];
        foreach (['total'=>['nom'=>'Ensemble']+$report['total']] + $report['postes'] as $key=>$row) {
            $levels[$key] = $row['seuil'];
            if ($row['seuil'] > ($before[$key] ?? 0)) {
                $changes[] = $row['nom'].' '.$row['seuil'].' %';
            }
        }
        if ($before !== $levels) {
            DB::table('budgets_mensuels')->where('id',$budget->id)->update(['seuils'=>json_encode($levels)]);
        }
        if ($changes) Inbox::budget($budget,$report['succursale'].' · '.implode(', ',$changes));
    }
}
