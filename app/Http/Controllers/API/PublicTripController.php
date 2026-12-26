<?php

namespace App\Http\Controllers\API;

use App\Models\Course;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

final class PublicTripController
{
    public static function published()
    {
        return Course::query()
            ->join('agences as a','a.Idagence','=','courses.Idagence')
            ->join('succursales as d', fn ($j) => $j->on('d.Idsuccursale','=','courses.Idsuccursale')
                ->on('d.Idagence','=','courses.Idagence'))
            ->join('succursales as f', fn ($j) => $j->on('f.Idsuccursale','=','courses.Idsuccursale_arrivee')
                ->on('f.Idagence','=','courses.Idagence'))
            ->leftJoin('itineraries as i', fn ($j) => $j->on('i.Iditinerary','=','courses.Iditinerary')
                ->on('i.Idagence','=','courses.Idagence'))
            ->where('a.statut_enum','actif')->where('courses.publiee',true)
            ->where('courses.statut_enum','en_attente')->whereNull('courses.depart_signale_le')
            ->whereIn('courses.type_course',['passager','mixte'])->where('courses.departureTime','>',now())
            ->whereDoesntHave('passagers', fn ($q) => $q->whereNull('annule_le')->whereNull('tarif_unitaire'))
            ->select(['courses.Idcource','courses.Idagence','courses.Idsuccursale','courses.marge_guichet','courses.departureTime','courses.arrivalTime',
                'a.conditions_vente as regles_publiques','a.nom as agence','d.ville as depart','f.ville as arrivee','i.prix_base_passager as tarif'])
            ->withSeatAvailability();
    }

    public function __invoke(Request $request)
    {
        $request->validate([
            'agence'=>'sometimes|integer|min:1',
            'depart'=>'nullable|string|max:80', 'arrivee'=>'nullable|string|max:80',
            'date'=>'nullable|date_format:Y-m-d', 'tri'=>'in:heure,prix', 'page'=>'integer|min:1|max:10000',
        ]);
        $trips = self::published();
        if ($request->filled('agence')) $trips->where('courses.Idagence',$request->integer('agence'));
        foreach (['depart'=>'d.ville','arrivee'=>'f.ville'] as $key=>$column) {
            if ($request->filled($key)) {
                $term = strtr(trim($request->input($key)), ['!'=>'!!','%'=>'!%','_'=>'!_']);
                $trips->whereRaw("LOWER($column) LIKE LOWER(?) ESCAPE '!'", ["%$term%"]);
            }
        }
        if ($request->filled('date')) {
            $start = Carbon::parse($request->input('date'),'Africa/Lubumbashi')->startOfDay()->utc();
            $trips->where('courses.departureTime','>=',$start)->where('courses.departureTime','<',$start->copy()->addDay());
        }
        if ($request->input('tri') === 'prix') {
            $trips->orderByRaw('CASE WHEN i.prix_base_passager IS NULL THEN 1 ELSE 0 END')->orderBy('i.prix_base_passager');
        }
        $page = $trips->orderBy('courses.departureTime')->orderBy('courses.Idcource')->paginate(15);
        return [
            'current_page'=>$page->currentPage(), 'last_page'=>$page->lastPage(), 'total'=>$page->total(),
            'data'=>$page->getCollection()->map(fn ($trip) => [
                'id'=>$trip->getKey(), 'agence'=>$trip->agence, 'depart'=>$trip->depart, 'arrivee'=>$trip->arrivee,
                'depart_le'=>$trip->departureTime->toISOString(), 'arrivee_le'=>$trip->arrivalTime?->toISOString(),
                'limite_guichet'=>\App\Services\SalesRules::deadline($trip,
                    (json_decode($trip->regles_publiques??'{}',true)??[]) + \App\Services\SalesRules::DEFAULTS)->toISOString(),
                'tarif_cdf'=>$trip->tarif, 'places_libres'=>$trip->availableSeats(),
            ]),
        ];
    }
}
