<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Course;
use Illuminate\Http\Request;

class TransactionFinanceController extends Controller
{
    use FinanceScope;

    public function index(Request $request)
    {
        return $this->entries($request, false);
    }

    public function show(Request $request, $id)
    {
        return ['data' => $this->scoped($request, false)->with('course', 'succursale')->findOrFail($id)];
    }

    public function store(Request $request)
    {
        return $this->record($request, false);
    }

    public function annuler(Request $request, $id)
    {
        return $this->cancel($request, $id, false);
    }

    public function rapport(Request $request)
    {
        $this->access($request);
        $request->validate(['type' => 'prohibited']);
        $income = $this->filtered($request, false)->whereNull('annule_le');
        $expenses = $this->filtered($request, true)->whereNull('annule_le');
        $totals = [];
        $agencyIds = [];
        foreach (['recettes' => $income, 'depenses' => $expenses] as $key => $query) {
            $category = $key === 'recettes' ? 'Type_Transaction_Enum' : 'typeDepense_ENUM';
            $amount = $key === 'recettes' ? 'montant' : 'Montant';
            $groups = (clone $query)->select('devise', 'Idagence', $category)
                ->selectRaw("SUM(ROUND($amount * 100)) as cents")
                ->groupBy('devise', 'Idagence', $category)->toBase()->get();
            foreach ($groups as $group) {
                $currency = $group->devise;
                $totals[$currency] ??= ['recettes' => 0, 'depenses' => 0, 'commissions' => 0,
                    'categories' => ['recettes' => [], 'depenses' => []]];
                $totals[$currency][$key] += (int) $group->cents;
                $type = $group->$category;
                $totals[$currency]['categories'][$key][$type] = ($totals[$currency]['categories'][$key][$type] ?? 0) + (int) $group->cents;
                $id = $group->Idagence ?? 0;
                $agencyIds[$id] = $id;
                $totals[$currency]['agences'][$id] ??= ['Idagence' => $id, 'recettes' => 0, 'depenses' => 0];
                $totals[$currency]['agences'][$id][$key] += (int) $group->cents;
            }
        }

        // Les commissions font partie des recettes. Une course ne compte qu'une fois.
        if (isset($totals['CDF'])) {
            $ids = (clone $income)->where('devise', 'CDF')->whereNotNull('Idcource')
                ->where(fn ($q) => $q->where('description', 'like', 'Part agence%')
                    ->orWhere('description', 'like', 'Frais de suivi%'))->select('Idcource');
            $totals['CDF']['commissions'] = (int) Course::whereIn('Idcource', $ids)->where('statut_enum', 'termine')
                ->selectRaw('SUM(ROUND(frais_fret * 100)) as cents')->toBase()->value('cents');
        }
        $names = \App\Models\Agence::whereKey(array_values($agencyIds))->pluck('nom', 'Idagence');
        foreach ($totals as &$row) {
            foreach (['recettes', 'depenses'] as $key) {
                $row['categories'][$key] = (object) array_map(fn ($cents) => $cents / 100, $row['categories'][$key]);
            }
            $row['agences'] = array_values(array_map(function ($agency) use ($names) {
                $agency['nom'] = $names[$agency['Idagence']] ?? 'Sans agence';
                $agency['solde'] = ($agency['recettes'] - $agency['depenses']) / 100;
                $agency['recettes'] /= 100;
                $agency['depenses'] /= 100;
                return $agency;
            }, $row['agences']));
            $row['solde'] = ($row['recettes'] - $row['depenses']) / 100;
            foreach (['recettes', 'depenses', 'commissions'] as $key) {
                $row[$key] /= 100;
            }
        }
        unset($row);
        return ['success' => true, 'data' => (object) $totals];
    }
}
