<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Itinerary;
use App\Models\Maintenance;
use App\Models\Succursale;
use App\Models\Vehicule;
use Illuminate\Http\Request;

class ProfitController extends Controller
{
    use FinanceScope;

    public function options(Request $r)
    {
        $user = $r->user();
        $driver = $user->role_enum === 'chauffeur';
        if (!$driver) $this->access($r);
        $agency = $user->role_enum === 'superAdmin' ? $r->integer('Idagence') : $user->Idagence;
        $branch = $user->role_enum !== 'superAdmin' && $user->Idsuccursale ? $user->Idsuccursale : $r->integer('Idsuccursale');
        abort_unless($agency,422,'Agence requise.');
        $scope = ['Idagence'=>$agency];
        if ($branch) $scope['Idsuccursale'] = $branch;
        $trips = Course::where($scope)->where('statut_enum','!=','annulee');
        if ($driver) {
            abort_unless($user->chauffeur,403);
            $trips->where('Idchauffeur',$user->chauffeur->Idchauffeur);
        }
        return ['data'=>[
            'courses'=>$trips->latest('Idcource')->get(['Idcource','nomCourse','Idvehicule','departureTime']),
            'vehicules'=>$driver ? [] : Vehicule::where($scope)->orderBy('immatriculation')->get(['Idvehicule','immatriculation']),
        ]];
    }

    public function loyalty(Request $r)
    {
        $this->access($r);
        $data=$r->validate(['Idagence'=>'sometimes|integer|min:1','Idsuccursale'=>'sometimes|integer|min:1',
            'alertes'=>'sometimes|boolean','devise'=>'sometimes|in:CDF','du'=>'sometimes|date_format:Y-m-d',
            'au'=>'sometimes|date_format:Y-m-d'.($r->filled('du')?'|after_or_equal:du':''),
            'page'=>'sometimes|integer|min:1']);
        $scope=[];
        foreach (['Idagence','Idsuccursale'] as $key) {
            $fixed=$r->user()->role_enum!=='superAdmin'?$r->user()->$key:null;
            abort_if($fixed && isset($data[$key]) && $fixed!=$data[$key],403);
            if ($value=$fixed ?: ($data[$key]??null)) $scope[$key]=$value;
        }
        $report=\Illuminate\Support\Facades\DB::transaction(fn()=>\App\Services\LoyaltyFinance::report(
            $scope,$data['du']??null,$data['au']??null,$r->integer('page',1),$r->boolean('alertes')));
        return response()->json($report)->header('Cache-Control','private, no-store');
    }

    public function index(Request $r)
    {
        $this->access($r);
        $r->validate(['devise'=>'required|in:CDF,USD']);
        $groups = ['courses'=>[], 'vehicules'=>[], 'itineraires'=>[], 'succursales'=>[]];
        $empty = ['recettes'=>0,'depenses'=>0,'resultat'=>0,'carburant'=>0,'volume'=>0,'postes'=>[]];
        $total = $empty;
        $months = $samples = [];
        $add = function (&$row, $side, $amount, $label, $volume) {
            $row[$side] += $amount;
            $row['resultat'] = $row['recettes'] - $row['depenses'];
            if ($side === 'depenses') {
                $row['postes'][$label] = ($row['postes'][$label] ?? 0) + $amount;
                if ($label === 'carburant') {
                    $row['carburant'] += $amount;
                    $row['volume'] += $volume;
                }
            }
        };
        foreach ([false,true] as $expense) {
            $side = $expense ? 'depenses' : 'recettes';
            $query = $this->filtered($r,$expense)->whereNull('annule_le');
            $query->chunkById(500, function ($items) use ($expense,$side,$empty,$add,&$groups,&$total,&$months,&$samples) {
                $trips = Course::whereKey($items->pluck('Idcource')->filter()->unique()->all())
                    ->get(['Idcource','Idvehicule','Iditinerary','nomCourse'])->keyBy('Idcource');
                $repairs = $expense ? Maintenance::whereKey($items->pluck('IdMaintenance')->filter()->unique()->all())
                    ->pluck('Idvehicule','IdMaintenance') : [];
                foreach ($items as $entry) {
                    $trip = $trips->get($entry->Idcource);
                    $vehicle = $expense ? ($entry->Idvehicule ?? $repairs[$entry->IdMaintenance] ?? $trip?->Idvehicule) : $trip?->Idvehicule;
                    $amount = (int) round(($expense ? $entry->Montant : $entry->montant) * 100);
                    $label = $entry->poste ?? $entry->typeDepense_ENUM ?? 'autre';
                    $volume = (int) round(($entry->litres ?? 0) * 100);
                    $date = ($expense ? $entry->Date_Depense : $entry->Date_Paiement)
                        ?->copy()->setTimezone('Africa/Lubumbashi');
                    $month = $date?->format('Y-m') ?? 'Sans date';
                    $months[$month] ??= ['mois'=>$month,'recettes'=>0,'depenses'=>0,'resultat'=>0];
                    $months[$month][$side] += $amount;
                    $months[$month]['resultat'] += $expense ? -$amount : $amount;
                    if ($expense && $amount > 0) {
                        $samples[$label][$entry->IdDepense] = $amount;
                    }
                    $add($total, $side, $amount, $label, $volume);
                    foreach (['courses'=>$entry->Idcource,'vehicules'=>$vehicle,
                        'itineraires'=>$trip?->Iditinerary,'succursales'=>$entry->Idsuccursale] as $key=>$id) {
                        $id = $id ?: 0;
                        $groups[$key][$id] ??= $empty + ['id'=>$id];
                        if ($key === 'courses' && $trip) $groups[$key][$id]['nom'] = $trip->nomCourse;
                        $add($groups[$key][$id], $side, $amount, $label, $volume);
                    }
                }
            });
        }
        foreach ($groups as $key=>&$rows) {
            $ids = array_keys($rows);
            $names = match ($key) {
                'vehicules'=>Vehicule::whereKey($ids)->pluck('immatriculation','Idvehicule'),
                'succursales'=>Succursale::whereKey($ids)->pluck('nom','Idsuccursale'),
                'itineraires'=>Itinerary::whereKey($ids)->pluck('nom','Iditinerary'),
                default=>[],
            };
            foreach ($rows as $id=>&$row) {
                $row['nom'] ??= $names[$id] ?? ($id ? "#$id" : 'Non affecté');
            }
            unset($row);
            $rows = collect($rows)->sortByDesc('resultat')->values()->all();
        }
        krsort($months);
        $alerts = [];
        foreach ($samples as $label=>$values) {
            if (count($values) < 5) continue;
            $median = collect($values)->median();
            foreach ($values as $id=>$amount) {
                if ($amount >= 2 * $median) {
                    $alerts[] = ['id'=>$id,'poste'=>$label,'montant'=>$amount,
                        'mediane'=>(int)round($median),'effectif'=>count($values)];
                }
            }
        }
        $largest = collect($alerts)->sortByDesc('montant')->take(10)->values();
        $details = $this->scoped($r,true)->whereKey($largest->pluck('id')->all())
            ->get(['IdDepense','Libelle','Date_Depense','Idcource'])->keyBy('IdDepense');
        $largest = $largest->map(function ($alert) use ($details) {
            $entry = $details->get($alert['id']);
            return $alert + ['libelle'=>$entry?->Libelle,'course'=>$entry?->Idcource,
                'jour'=>$entry?->Date_Depense?->setTimezone('Africa/Lubumbashi')->toDateString()];
        });
        return ['data'=>['total'=>$total,'mois'=>array_values($months),'alertes'=>$largest,
            'nombre_alertes'=>count($alerts)] + $groups];
    }
}
