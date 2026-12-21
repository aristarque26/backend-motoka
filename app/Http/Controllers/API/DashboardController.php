<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Vehicule;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    use FinanceScope;

    private const ZONE = 'Africa/Lubumbashi';

    private function balance(array $values): array
    {
        return [
            'recettes' => $values[0] / 100,
            'depenses' => $values[1] / 100,
            'solde' => ($values[0] - $values[1]) / 100,
        ];
    }

    public function index(Request $request)
    {
        $this->access($request);
        $request->validate([
            'jours' => 'sometimes|integer|in:7,30,90',
            'au' => 'sometimes|date_format:Y-m-d|before_or_equal:'.now(self::ZONE)->toDateString(),
            'devise' => 'sometimes|in:CDF,USD',
            'Idagence' => 'sometimes|integer|min:1',
            'Idsuccursale' => 'sometimes|integer|min:1',
        ]);
        $actor = $request->user();
        $root = $actor->role_enum === 'superAdmin';
        $agency = $root ? $request->integer('Idagence') : $actor->Idagence;
        $branch = (!$root && $actor->Idsuccursale) ? $actor->Idsuccursale : $request->integer('Idsuccursale');
        abort_if(($request->filled('Idagence') && $agency != $request->Idagence)
            || ($request->filled('Idsuccursale') && $branch != $request->Idsuccursale), 403);

        $days = $request->integer('jours', 30);
        $currency = $request->input('devise', 'CDF');
        $end = Carbon::parse($request->input('au', 'today'), self::ZONE)->startOfDay()->addDay();
        $start = $end->copy()->subDays($days);
        $previous = $start->copy()->subDays($days);
        $scope = function ($query) use ($agency, $branch) {
            if ($agency) {
                $query->where('Idagence', $agency);
            }
            if ($branch) {
                $query->where('Idsuccursale', $branch);
            }
            return $query;
        };
        $totals = $before = [0, 0];
        $timeline = $branches = $fleet = [];
        for ($i = 0; $i < $days; $i++) {
            $timeline[$start->copy()->addDays($i)->toDateString()] = [0, 0];
        }

        // Aggregate the two journals separately to avoid multiplying payments by maintenance rows.
        foreach ([['Date_Paiement','montant','Idcource'], ['Date_Depense','Montant','IdMaintenance']] as $side => [$date,$amount,$link]) {
            $journal = $scope($this->scoped($request, (bool) $side))->whereNull('annule_le')
                ->where('devise', $currency)->where($date, '>=', $previous->copy()->utc())
                ->where($date, '<', $end->copy()->utc());
            $before[$side] = (int) (clone $journal)->where($date, '<', $start->copy()->utc())
                ->selectRaw("SUM(ROUND($amount * 100)) AS cents")->toBase()->value('cents');
            $journal->where($date, '>=', $start->copy()->utc());
            $records = (clone $journal)->select([$date, $amount, 'Idsuccursale'])->toBase()->cursor();
            foreach ($records as $row) {
                $day = Carbon::parse($row->$date, 'UTC')->setTimezone(self::ZONE)->toDateString();
                $cents = (int) round($row->$amount * 100);
                $totals[$side] += $cents;
                $timeline[$day][$side] += $cents;
                $key = $row->Idsuccursale ?? 0;
                $branches[$key] ??= [0, 0];
                $branches[$key][$side] += $cents;
            }

            if ($side) {
                $manual = (clone $journal)->whereNotNull('Idvehicule')->whereNull('IdMaintenance')
                    ->select('Idvehicule')->selectRaw("SUM(ROUND($amount * 100)) as cents")->groupBy('Idvehicule')->toBase()->get();
                foreach ($manual as $vehicle) {
                    $fleet[$vehicle->Idvehicule] ??= [0, 0];
                    $fleet[$vehicle->Idvehicule][$side] += (int) $vehicle->cents;
                }
            }
            $source = $side ? 'maintenances' : 'courses';
            $linked = DB::query()->fromSub($journal->select([$link, $amount]), 'entries')
                ->join($source, "entries.$link", '=', "$source.$link")
                ->whereNotNull("$source.Idvehicule")->groupBy("$source.Idvehicule")
                ->select("$source.Idvehicule")->selectRaw("SUM(ROUND(entries.$amount * 100)) AS cents")->get();
            foreach ($linked as $vehicle) {
                $fleet[$vehicle->Idvehicule] ??= [0, 0];
                $fleet[$vehicle->Idvehicule][$side] += (int) $vehicle->cents;
            }
        }

        $names = DB::table('succursales')->whereIn('Idsuccursale', array_keys($branches))->pluck('nom', 'Idsuccursale');
        $plates = DB::table('vehicules')->whereIn('Idvehicule', array_keys($fleet))->pluck('immatriculation', 'Idvehicule');
        $drivers = $scope(Course::query())->where('statut_enum', 'termine')
            ->where('terminee_le', '>=', $start->copy()->utc())->where('terminee_le', '<', $end->copy()->utc())
            ->select('Idchauffeur')->selectRaw('COUNT(*) AS courses, SUM(Distance_Km) AS km')
            ->groupBy('Idchauffeur')->orderByDesc('courses')->orderByDesc('km')->orderBy('Idchauffeur')->toBase()->get();
        $driverNames = DB::table('chauffeurs')->whereIn('Idchauffeur', $drivers->pluck('Idchauffeur'))->pluck('nomChauffeur', 'Idchauffeur');

        return ['data' => [
            'du' => $start->toDateString(), 'au' => $end->copy()->subDay()->toDateString(), 'devise' => $currency,
            'actuel' => $this->balance($totals), 'precedent' => $this->balance($before),
            'serie' => collect($timeline)->map(fn ($v, $day) => ['date'=>$day] + $this->balance($v))->values(),
            'succursales' => collect($branches)->map(fn ($v, $id) => [
                'id'=>$id, 'nom'=>$names[$id] ?? 'Sans succursale',
            ] + $this->balance($v))->sortByDesc('solde')->values(),
            'vehicules' => collect($fleet)->map(fn ($v, $id) => [
                'id'=>$id, 'nom'=>$plates[$id] ?? "Véhicule #$id",
            ] + $this->balance($v))->sortByDesc('solde')->values(),
            'immobilises' => $scope(Vehicule::query())->whereIn('statut_enum', ['maintenance','hors_service'])->count(),
            'courses_terminees' => $drivers->sum('courses'),
            'chauffeurs' => $drivers->map(fn ($d) => [
                'id'=>$d->Idchauffeur, 'nom'=>$driverNames[$d->Idchauffeur] ?? 'Non affecté',
                'courses'=>(int) $d->courses, 'km'=>round($d->km, 2),
            ]),
        ]];
    }
}
