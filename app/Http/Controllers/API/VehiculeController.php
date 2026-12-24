<?php

namespace App\Http\Controllers\API;

use App\Services\RecordHistory;

use App\Http\Controllers\Controller;
use App\Models\Vehicule;
use App\Http\Resources\VehiculeResource;
use App\Http\Requests\StoreVehiculeRequest;
use App\Http\Requests\UpdateVehiculeRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VehiculeController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth:sanctum');
    }

    private function fleet(Request $request, bool $options = false)
    {
        $actor = $request->user();
        $roles = ['superAdmin', 'adminAgence', 'dispatcher', 'adminSuccursale'];
        abort_unless(in_array($actor->role_enum, $roles), 403);
        $query = Vehicule::query();
        if ($actor->role_enum !== 'superAdmin') {
            abort_unless($actor->Idagence, 403);
            abort_if($actor->role_enum === 'adminSuccursale' && !$actor->Idsuccursale, 403);
            $query->where('Idagence', $actor->Idagence);
            if ($actor->Idsuccursale && !$options) {
                $query->where('Idsuccursale', $actor->Idsuccursale);
            }
        }
        return $query->when($request->filled('Idagence'), fn ($q) => $q->where('Idagence', $request->integer('Idagence')));
    }

    private function checkAccess(Request $request, Vehicule $vehicule, bool $write = false): void
    {
        abort_if($write && !in_array($request->user()->role_enum, ['adminAgence', 'superAdmin', 'adminSuccursale']), 403);
        abort_unless($this->fleet($request)->whereKey($vehicule->getKey())->exists(), 403);
    }

    public function index(Request $request)
    {
        $request->validate(['statut_enum' => 'in:disponible,en_mission,maintenance,hors_service', 'q' => 'string|max:100']);
        $query = $this->fleet($request)->with('agence', 'succursale');
        if ($request->filled('q')) {
            $like = '%'.$request->string('q').'%';
            $query->where(fn ($q) => $q->where('immatriculation', 'like', $like)
                ->orWhere('marque', 'like', $like)->orWhere('modele', 'like', $like));
        }
        if ($request->filled('statut_enum')) {
            $query->where('statut_enum', $request->statut_enum);
        }
        return VehiculeResource::collection($query->latest('Idvehicule')->paginate(20));
    }

    private function fields(Request $request, ?Vehicule $vehicle = null): array
    {
        $data = $request->validated();
        $agency = $vehicle?->Idagence ?? $data['Idagence'];
        $user = $request->user();
        if ($user->role_enum !== 'superAdmin' && $user->Idsuccursale) {
            $data['Idsuccursale'] = $user->Idsuccursale;
        }
        if (isset($data['Idsuccursale'])) {
            abort_unless(\App\Models\Succursale::whereKey($data['Idsuccursale'])->where('Idagence', $agency)->exists(),
                422, 'Succursale hors agence.');
        }
        if (($data['proprietaire_type'] ?? $vehicle?->proprietaire_type) === 'chauffeur') {
            $owner = array_key_exists('Idchauffeur', $data) ? $data['Idchauffeur'] : $vehicle?->Idchauffeur;
            abort_unless($owner && \App\Models\Chauffeur::whereKey($owner)->where('Idagence', $agency)
                ->when($user->role_enum === 'adminSuccursale', fn ($q) => $q->whereHas('utilisateur',
                    fn ($u) => $u->where('Idsuccursale', $user->Idsuccursale)))->exists(),
                422, 'Sélectionnez un propriétaire de cette agence.');
        } else {
            $data['Idchauffeur'] = null;
        }
        if ($vehicle) {
            if (isset($data['kilometrage']) && $data['kilometrage'] > $vehicle->kilometrage) {
                $data['km_estimes'] = 0;
            }
            abort_if(($data['kilometrage'] ?? $vehicle->kilometrage) < $vehicle->kilometrage, 422, 'Kilométrage inférieur au relevé actuel.');
            abort_if(($data['statut_enum'] ?? '') === 'en_mission' && $vehicle->statut_enum !== 'en_mission',
                409, 'Une course doit démarrer pour passer en mission.');
            if ($vehicle->statut_enum === 'en_mission' || $vehicle->courses()->where('statut_enum', 'en_cours')->exists()) {
                abort_if(($data['statut_enum'] ?? $vehicle->statut_enum) !== $vehicle->statut_enum ||
                    (array_key_exists('Idsuccursale', $data) && $data['Idsuccursale'] != $vehicle->Idsuccursale),
                    409, 'Terminez la mission avant cette modification.');
            }
            if (($data['statut_enum'] ?? '') === 'disponible' && $vehicle->statut_enum !== 'disponible') {
                foreach (['Date_Expir_Assurance', 'visiteTech'] as $field) {
                    abort_if(\Illuminate\Support\Carbon::parse($data[$field] ?? $vehicle->$field)->lt(today()), 422, 'Documents expirés.');
                }
            }
        }
        return $data;
    }

    public function store(StoreVehiculeRequest $request)
    {
        return (new VehiculeResource(Vehicule::create($this->fields($request))))->response()->setStatusCode(201);
    }

    public function show(Request $request, Vehicule $vehicule)
    {
        $this->checkAccess($request, $vehicule);
        if ($request->rubrique === 'courses') {
            return RecordHistory::courses($request, DB::table('courses')->where('Idagence', $vehicule->Idagence)
                ->where('Idvehicule', $vehicule->getKey())->when($request->user()->role_enum === 'adminSuccursale',
                    fn ($q) => $q->where(fn ($sub) => $sub->where('Idsuccursale', $request->user()->Idsuccursale)
                        ->orWhere('Idsuccursale_arrivee', $request->user()->Idsuccursale))));
        }
        return new VehiculeResource($vehicule->load('agence', 'succursale', 'proprietaire:Idchauffeur,nomChauffeur'));
    }

    public function update(UpdateVehiculeRequest $request, Vehicule $vehicule)
    {
        return DB::transaction(function () use ($request, $vehicule) {
            $vehicle = Vehicule::lockForUpdate()->findOrFail($vehicule->getKey());
            $this->checkAccess($request, $vehicle, true);
            $vehicle->fill($this->fields($request, $vehicle));
            if ($vehicle->isDirty(['CapacitePassagers','Capacite'])) {
                $this->checkSeats($vehicle, $vehicle->plan_sieges['bloques'] ?? []);
            }
            $vehicle->save();
            return new VehiculeResource($vehicle);
        });
    }

    private function checkSeats(Vehicule $vehicle, array $blocked): void
    {
        $limit = (int) ($vehicle->CapacitePassagers ?? $vehicle->Capacite);
        abort_if($blocked && max($blocked) > $limit, 422, 'Un siège bloqué dépasse la capacité du véhicule.');
        foreach ($vehicle->courses()->whereIn('statut_enum',['en_attente','en_cours'])->lockForUpdate()->get() as $trip) {
            abort_if($trip->statut_enum === 'en_cours', 409, 'Attendez la fin de la course avant de modifier les places.');
            \App\Models\Passager::expireDue($trip->getKey());
            $rows = $trip->passagers()->whereNull('annule_le')->lockForUpdate()->get(['sieges','nombre_sieges']);
            $used = $rows->flatMap(fn ($p) => $p->sieges ?? []);
            abort_if($used->intersect($blocked)->isNotEmpty() || $used->max() > $limit ||
                $rows->sum('nombre_sieges') > $limit - count($blocked), 409,
                'Ce plan est incompatible avec les réservations de la course #'.$trip->getKey().'.');
        }
    }

    public function seatPlan(Request $request, Vehicule $vehicule)
    {
        $this->checkAccess($request, $vehicule, true);
        $plan = $request->validate([
            'disposition'=>'required|in:1+1,1+2,2+1,2+2,2+3',
            'bloques'=>'present|array|list|max:10000', 'bloques.*'=>'integer|min:1|distinct',
        ]);
        $plan['bloques'] = array_map('intval', $plan['bloques']);
        sort($plan['bloques']);
        return DB::transaction(function () use ($request, $vehicule, $plan) {
            $vehicle = Vehicule::lockForUpdate()->findOrFail($vehicule->getKey());
            $this->checkAccess($request, $vehicle, true);
            $this->checkSeats($vehicle, $plan['bloques']);
            $vehicle->plan_sieges = $plan;
            $vehicle->save();
            return new VehiculeResource($vehicle);
        }, 3);
    }

    public function destroy(Request $request, Vehicule $vehicule)
    {
        return DB::transaction(function () use ($request, $vehicule) {
            $vehicle = Vehicule::lockForUpdate()->findOrFail($vehicule->getKey());
            $this->checkAccess($request, $vehicle, true);
            abort_if($vehicle->statut_enum === 'en_mission' || $vehicle->courses()->exists() ||
                $vehicle->maintenances()->exists() || $vehicle->alertesMaintenance()->exists() || $vehicle->trackingGPS()->exists(),
                409, 'Ce véhicule a un historique. Placez-le hors service.');
            $vehicle->delete();
            return ['message' => 'Véhicule supprimé'];
        });
    }

    public function recordMaintenance(Request $request, Vehicule $vehicule)
    {
        $this->checkAccess($request, $vehicule, true);
        $data = $request->validate([
            'reference' => 'required|string|max:64',
            'Date_maintenance' => 'required|date_format:Y-m-d|before_or_equal:today',
            'Type_Enum' => 'required|in:vidange,pneus,freins,moteur,electrique,autres',
            'Kilometrage' => 'required|integer|min:0|max:2147483647',
            'prochain_km' => 'nullable|integer|gt:Kilometrage|max:2147483647',
            'CoutMaintenance' => 'required|numeric|decimal:0,2|min:0|max:9999999999999.99',
            'Description' => 'nullable|string|max:50',
        ]);

        return DB::transaction(function () use ($request, $vehicule, $data) {
            $vehicle = Vehicule::lockForUpdate()->findOrFail($vehicule->getKey());
            $this->checkAccess($request, $vehicle, true);
            $existing = $vehicle->maintenances()->where('reference', $data['reference'])->first();
            if ($existing) {
                abort_if((clone $existing)->fill($data)->isDirty(), 409, 'Référence déjà utilisée pour un autre entretien.');
                return response()->json(['data' => $existing->load('depense')]);
            }
            abort_if($vehicle->statut_enum === 'en_mission' || $vehicle->courses()->where('statut_enum', 'en_cours')->exists(),
                409, 'Terminez la mission avant de saisir un entretien.');
            abort_if($data['Kilometrage'] < $vehicle->kilometrage, 422, 'Le relevé est inférieur au compteur actuel.');
            abort_if($vehicle->maintenances()->whereDate('Date_maintenance', '>', $data['Date_maintenance'])->exists(),
                422, 'Un entretien plus récent est déjà enregistré.');

            $entry = $vehicle->maintenances()->create($data);
            $vehicle->update(['kilometrage' => $data['Kilometrage'], 'km_estimes' => 0]);
            if ($data['CoutMaintenance'] > 0) {
                $entry->depense()->create([
                    'Libelle' => mb_substr($data['Type_Enum'].' · '.$vehicle->immatriculation, 0, 50),
                    'Montant' => $entry->CoutMaintenance, 'typeDepense_ENUM' => 'maintenance',
                    'Date_Depense' => $entry->Date_maintenance, 'Idagence' => $vehicle->Idagence,
                    'Idsuccursale' => $vehicle->Idsuccursale,
                ]);
            }
            return response()->json(['data' => $entry->load('depense')], 201);
        });
    }

    public function maintenances(Request $request, Vehicule $vehicule)
    {
        $this->checkAccess($request, $vehicule);
        if ($request->has('taille')) {
            $query = $vehicule->maintenances()->with('depense')->latest('Date_maintenance')->latest('IdMaintenance');
            return RecordHistory::page($request, $query)->toArray() + ['cout_total'=>$vehicule->maintenances()->sum('CoutMaintenance')];
        }
        return ['data' => $vehicule->maintenances()->with('depense')->latest('Date_maintenance')->latest('IdMaintenance')->get()];
    }

    public function alertes(Request $request, Vehicule $vehicule)
    {
        $this->checkAccess($request, $vehicule);
        return ['data' => \App\Services\VehicleAlerts::items($vehicule)];
    }

    public function getDisponibles(Request $request)
    {
        $branch = $request->user()->role_enum === 'superAdmin' ? null : $request->user()->Idsuccursale;
        return VehiculeResource::collection($this->fleet($request, true)
            ->available($branch ?: $request->integer('Idsuccursale'))->get());
    }

    public function getEnMission(Request $request)
    {
        return VehiculeResource::collection($this->fleet($request)->where('statut_enum', 'en_mission')->get());
    }

    public function getEnMaintenance(Request $request)
    {
        return VehiculeResource::collection($this->fleet($request)->where('statut_enum', 'maintenance')->get());
    }

    public function assignerCourse(Request $request, Vehicule $vehicule)
    {
        $this->checkAccess($request, $vehicule);
        $input = $request->validate(['Idcourse' => 'required|integer', 'Idchauffeur' => 'required|integer']);
        $request->replace(['Idvehicule' => $vehicule->getKey(), 'Idchauffeur' => $input['Idchauffeur']]);
        $response = app(CourseControlleur::class)->update($request, $input['Idcourse']);
        return $response->isSuccessful() ? new VehiculeResource($vehicule->refresh()) : $response;
    }

    private function transition(Request $request, Vehicule $vehicule, string $to, ?string $from = null)
    {
        return DB::transaction(function () use ($request, $vehicule, $to, $from) {
            $vehicle = Vehicule::lockForUpdate()->findOrFail($vehicule->getKey());
            $this->checkAccess($request, $vehicle, true);
            abort_if($from && $vehicle->statut_enum !== $from, 409, 'Statut incompatible.');
            abort_if($vehicle->courses()->where('statut_enum', 'en_cours')->exists(), 409, 'Mission en cours.');
            if ($to === 'disponible') {
                abort_if($vehicle->Date_Expir_Assurance->lt(today()) || $vehicle->visiteTech->lt(today()), 422, 'Documents expirés.');
            }
            $vehicle->update(['statut_enum' => $to]);
            return new VehiculeResource($vehicle);
        });
    }

    public function liberer(Request $request, Vehicule $vehicule)
    {
        return $this->transition($request, $vehicule, 'disponible', 'en_mission');
    }

    public function mettreMaintenance(Request $request, Vehicule $vehicule)
    {
        $request->validate(['motif' => 'required|string|max:255', 'date_retour_prevu' => 'required|date|after:today']);
        return $this->transition($request, $vehicule, 'maintenance');
    }

    public function remettreEnService(Request $request, Vehicule $vehicule)
    {
        return $this->transition($request, $vehicule, 'disponible', 'maintenance');
    }

    public function updateKilometrage(Request $request, Vehicule $vehicule)
    {
        return DB::transaction(function () use ($request, $vehicule) {
            $vehicle = Vehicule::lockForUpdate()->findOrFail($vehicule->getKey());
            $this->checkAccess($request, $vehicle, true);
            $vehicle->update($request->validate(['kilometrage' => 'required|integer|min:'.$vehicle->kilometrage]) + ['km_estimes'=>0]);
            return new VehiculeResource($vehicle);
        });
    }
}
