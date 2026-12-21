<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Itinerary;
use App\Models\Succursale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ItineraryController extends Controller
{
    private const RELATIONS = [
        'agence:Idagence,nom', 'branchDepart:Idsuccursale,nom,ville', 'branchArrivee:Idsuccursale,nom,ville',
    ];

    private function visible(Request $request, bool $write = false)
    {
        $user = $request->user();
        $roles = ['superAdmin', 'adminAgence', 'adminSuccursale'];
        if (!$write) {
            $roles = [...$roles, 'dispatcher'];
        }
        abort_unless(in_array($user->role_enum, $roles, true), 403);
        $query = Itinerary::query();
        if ($user->role_enum !== 'superAdmin') {
            abort_unless($user->Idagence, 403);
            abort_if($user->role_enum === 'adminSuccursale' && !$user->Idsuccursale, 403);
            $query->where('Idagence', $user->Idagence)->forBranch($user->Idsuccursale);
        }
        if ($write && $user->role_enum === 'adminSuccursale') {
            $query->where(fn ($q) => $q->where('Idsuccursale', $user->Idsuccursale)
                ->orWhere('Idsuccursale_depart', $user->Idsuccursale));
        }
        return $query;
    }

    public function index(Request $request)
    {
        $query = $this->visible($request)->with(self::RELATIONS)->withCount('courses');
        $request->validate(['q' => 'nullable|string|max:100', 'page' => 'sometimes|integer|min:1',
            'Idagence' => 'sometimes|integer', 'Idsuccursale' => 'sometimes|integer']);
        if ($request->filled('Idagence')) {
            $query->where('Idagence', $request->integer('Idagence'));
        }
        if ($request->filled('Idsuccursale')) {
            $query->forBranch($request->integer('Idsuccursale'));
        }
        if ($request->filled('q')) {
            $like = '%'.$request->string('q').'%';
            $query->where(fn ($q) => $q->where('nom', 'like', $like)->orWhere('adresse_depart', 'like', $like)
                ->orWhere('adresse_arrivee', 'like', $like));
        }
        $query->latest('Iditinerary');
        return ['success' => true, 'data' => $request->has('page') ? $query->paginate(20) : $query->get()];
    }

    private function fields(Request $request, ?Itinerary $line = null): array
    {
        $user = $request->user();
        $required = $line ? 'sometimes|required' : 'required';
        $amount = 'nullable|numeric|decimal:0,2|min:0|max:9999999999999.99';
        $data = $request->validate([
            'etapes' => 'sometimes|array|list|max:3',
            'etapes.*' => 'required|integer|min:1|distinct',
            'nom' => "$required|string|max:255",
            'adresse_depart' => "$required|string|max:50",
            'adresse_arrivee' => "$required|string|max:50",
            'latitude_depart' => 'nullable|numeric|between:-90,90',
            'latitude_arrivee' => 'nullable|numeric|between:-90,90',
            'longitude_depart' => 'nullable|numeric|between:-180,180',
            'longitude_arrivee' => 'nullable|numeric|between:-180,180',
            'distance_km_estimee' => 'nullable|numeric|decimal:0,2|min:0.01|max:9999999999999.99',
            'prix_estime' => $amount, 'prix_base_passager' => $amount,
            'Idagence' => (!$line && $user->role_enum === 'superAdmin' ? 'required' : 'sometimes').'|integer|exists:agences,Idagence',
            'Idsuccursale' => 'nullable|integer', 'Idsuccursale_depart' => 'nullable|integer',
            'Idsuccursale_arrivee' => 'nullable|integer',
        ]);
        $agency = $line?->Idagence ?? ($user->role_enum === 'superAdmin' ? $data['Idagence'] : $user->Idagence);
        abort_if(isset($data['Idagence']) && $data['Idagence'] != $agency, 422, 'Agence incompatible.');
        $data['Idagence'] = $agency;
        $merged = $data + ($line?->getAttributes() ?? []);
        foreach (['depart', 'arrivee'] as $end) {
            if (isset($merged["latitude_$end"]) !== isset($merged["longitude_$end"])) {
                throw ValidationException::withMessages(["latitude_$end" => 'Renseignez la latitude et la longitude ensemble.']);
            }
        }
        foreach (['Idsuccursale', 'Idsuccursale_depart', 'Idsuccursale_arrivee'] as $key) {
            if (isset($data[$key]) && !Succursale::whereKey($data[$key])->where('Idagence', $agency)->exists()) {
                throw ValidationException::withMessages([$key => 'Succursale hors agence.']);
            }
        }
        if ($user->role_enum !== 'superAdmin' && $user->Idsuccursale) {
            $data['Idsuccursale'] = $data['Idsuccursale_depart'] = $user->Idsuccursale;
        }
        if ($line && $line->courses()->exists()) {
            foreach (['Idsuccursale', 'Idsuccursale_depart', 'Idsuccursale_arrivee'] as $key) {
                abort_if(array_key_exists($key, $data) && $data[$key] != $line->$key, 409,
                    'Cette ligne est utilisée. Créez une autre ligne pour changer de succursale.');
            }
        }
        if (isset($data['etapes'])) {
            $ids = array_map('intval', $data['etapes']);
            $old = $line?->etapes ?? [];
            if ($ids === array_column($old, 'Idsuccursale')) {
                unset($data['etapes']);
            } else {
                abort_if($line && $line->courses()->exists(), 409, 'Les étapes de cette ligne sont verrouillées.');
                $branches = Succursale::where('Idagence', $agency)->whereIn('Idsuccursale', $ids)
                    ->get(['Idsuccursale', 'nom', 'ville', 'adresse'])->keyBy('Idsuccursale');
                abort_if($branches->count() !== count($ids), 422, 'Choisissez des étapes distinctes de la même agence.');
                // Conserver les adresses de la ligne même si une succursale déménage.
                $data['etapes'] = array_map(fn ($id) => $branches[$id]->toArray(), $ids);
            }
        }
        $stops = $data['etapes'] ?? $line?->etapes ?? [];
        if ($stops) {
            $ends = $data + $merged;
            $points = [$ends['Idsuccursale_depart'] ?? null, $ends['Idsuccursale_arrivee'] ?? null,
                ...array_column($stops, 'Idsuccursale')];
            abort_if(in_array(null, $points, true) || count(array_unique($points)) !== count($points),
                422, 'Sélectionnez un départ, des étapes et une arrivée distincts.');
        }
        return $data;
    }

    private function result(Itinerary $line): array
    {
        return ['success' => true, 'data' => $line->load(self::RELATIONS)->loadCount('courses')];
    }

    public function store(Request $request)
    {
        $this->visible($request, true);
        return response()->json($this->result(Itinerary::create($this->fields($request))), 201);
    }

    public function show(Request $request, $id)
    {
        return $this->result($this->visible($request)->findOrFail($id));
    }

    public function update(Request $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $line = $this->visible($request, true)->lockForUpdate()->findOrFail($id);
            $line->update($this->fields($request, $line));
            return $this->result($line);
        });
    }

    public function destroy(Request $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $line = $this->visible($request, true)->lockForUpdate()->findOrFail($id);
            abort_if($line->courses()->exists(), 409, 'Cette ligne est utilisée par des courses.');
            $line->delete();
            return ['success' => true, 'message' => 'Itinéraire supprimé'];
        });
    }
}
