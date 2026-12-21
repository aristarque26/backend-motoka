<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Course;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PositionController extends Controller
{
    private function scoped(Request $request)
    {
        $user = $request->user();
        $query = Course::query();
        if ($user->role_enum === 'superAdmin') {
            return $query;
        }
        abort_unless($user->Idagence, 403);
        $query->where('Idagence', $user->Idagence);
        if ($user->role_enum === 'chauffeur') {
            $driver = $user->chauffeur?->Idchauffeur;
            abort_unless($driver, 403);
            return $query->where('Idchauffeur', $driver);
        }
        if ($user->role_enum === 'adminSuccursale') {
            abort_unless($user->Idsuccursale, 403);
            return $query->where(fn ($q) => $q->where('Idsuccursale', $user->Idsuccursale)
                ->orWhere('Idsuccursale_arrivee', $user->Idsuccursale));
        }
        abort_unless($user->role_enum === 'adminAgence', 403);
        return $query;
    }

    public function fleet(Request $request)
    {
        abort_if($request->user()->role_enum === 'chauffeur', 403);
        $now = now()->toImmutable();
        $trips = $this->scoped($request)->where('statut_enum', 'en_cours')->whereNull('arrivee_signale_le')
            ->with(['vehicule:Idvehicule,immatriculation', 'chauffeur:Idchauffeur,nomChauffeur'])
            ->get();
        $base = DB::table('trip_positions')->whereIn('Idcource', $trips->modelKeys());
        $latest = (clone $base)->where('created_at', '>=', $now->subDay())
            ->selectRaw('MAX(id)')->groupBy('Idcource');
        $groups = $base->where(fn ($q) => $q->where('created_at', '>=', $now->subMinutes(12))
            ->orWhereIn('id', $latest))->orderByDesc('created_at')->get()->groupBy('Idcource');

        return response()->json(['data' => $trips->map(function ($trip) use ($groups, $now) {
            $points = $groups->get($trip->getKey(), collect());
            $last = $points->first();
            $alerts = [];
            if (!$last) {
                $alerts[] = 'Aucun relevé';
            } elseif ($last->created_at < $now->subMinutes(2)->toDateTimeString()) {
                $alerts[] = 'Signal interrompu';
            } elseif ($this->stationary($points)) {
                $alerts[] = 'Arrêt prolongé';
            }
            if ($trip->departureTime && $trip->depart_confirme_le?->gt($trip->departureTime->copy()->addMinutes(15))) {
                $alerts[] = 'Départ en retard';
            }
            return [
                'id' => $trip->getKey(), 'nom' => $trip->nomCourse,
                'vehicule' => $trip->vehicule?->immatriculation,
                'chauffeur' => $trip->chauffeur?->nomChauffeur,
                'latitude' => $last?->latitude, 'longitude' => $last?->longitude,
                'le' => $last ? \Illuminate\Support\Carbon::parse($last->created_at)->toISOString() : null,
                'alertes' => $alerts,
            ];
        })])->header('Cache-Control', 'private, no-store');
    }

    private function stationary($points): bool
    {
        $last = $points->first();
        $previous = $start = strtotime($last->created_at);
        foreach ($points as $point) {
            $time = strtotime($point->created_at);
            $dx = ($point->longitude - $last->longitude) * cos(deg2rad($last->latitude));
            if ($previous - $time > 120 || $point->precision_m > 100 ||
                hypot($dx, $point->latitude - $last->latitude) * 111320 > 100) {
                return false;
            }
            if ($start - $time >= 600) {
                return true;
            }
            $previous = $time;
        }
        return false;
    }

    public function index(Request $request, int $id)
    {
        $course = $this->scoped($request)->findOrFail($id);
        $points = DB::table('trip_positions')->where('Idcource', $id)
            ->where('created_at', '>=', now()->subDay())->orderBy('id')
            ->get(['latitude', 'longitude', 'precision_m', 'created_at']);
        foreach ($points as $point) {
            $point->created_at = \Illuminate\Support\Carbon::parse($point->created_at)->toISOString();
        }
        return response()->json(['data' => $points, 'actif' => $course->statut_enum === 'en_cours'
            && !$course->arrivee_signale_le])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, int $id)
    {
        abort_unless($request->user()->role_enum === 'chauffeur', 403);
        $data = $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'precision_m' => 'nullable|numeric|min:0',
        ]);
        return DB::transaction(function () use ($request, $id, $data) {
            $course = $this->scoped($request)->lockForUpdate()->findOrFail($id);
            abort_if($course->statut_enum !== 'en_cours' || $course->arrivee_signale_le,
                409, 'Suivi fermé pour cette course.');
            abort_if(DB::table('trip_positions')->where('Idcource', $id)
                ->where('created_at', '>', now()->subSeconds(10))->exists(), 429, 'Position déjà reçue.');
            DB::table('trip_positions')->insert($data + ['Idcource' => $id, 'created_at' => now()]);
            return response()->noContent();
        });
    }
}
