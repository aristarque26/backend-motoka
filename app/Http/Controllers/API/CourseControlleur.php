<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Inbox;
use App\Models\Course;
use App\Models\Succursale;
use App\Models\Client;
use App\Models\Vehicule;
use Illuminate\Support\Facades\DB;
use App\Models\Chauffeur;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CourseControlleur extends Controller
{
    private function availableVehicle(int $id, int $agency, ?int $branch): Vehicule
    {
        $vehicle = Vehicule::whereKey($id)->where('Idagence', $agency)->available($branch)->lockForUpdate()->first();
        abort_unless($vehicle, 422, 'Véhicule indisponible, hors périmètre ou documents expirés.');
        return $vehicle;
    }

    private function releaseVehicle(?int $id): void
    {
        if ($id) {
            Vehicule::whereKey($id)->where('statut_enum', 'en_mission')
                ->whereDoesntHave('courses', fn ($q) => $q->where('statut_enum', 'en_cours'))
                ->update(['statut_enum' => 'disponible']);
        }
    }

    private function availableDriver(int $id, int $agency, ?int $branch): Chauffeur
    {
        $driver = Chauffeur::whereKey($id)->where('Idagence', $agency)->lockForUpdate()->first();
        abort_unless($driver && Chauffeur::whereKey($id)->available()->exists(), 422,
            'Chauffeur indisponible, hors agence ou permis expiré.');
        $assigned = $driver->utilisateur->Idsuccursale;
        abort_if($branch && $assigned && $assigned !== $branch, 422, 'Ce chauffeur dépend d’une autre succursale.');

        return $driver;
    }

    public function __construct()
    {
        $this->middleware('auth:sanctum');
        $this->middleware(function ($request, $next) {
            $user = $request->user();
            if ($user->role_enum === 'chauffeur') {
                abort_unless($user->Idagence && in_array($request->route()->getActionMethod(), ['index', 'show', 'signal']), 403);
                return $next($request);
            }
            abort_unless(in_array($user->role_enum, ['superAdmin', 'adminAgence', 'dispatcher', 'adminSuccursale']), 403);
            abort_if($user->role_enum !== 'superAdmin' && !$user->Idagence, 403);
            abort_if($user->role_enum === 'adminSuccursale' && !$user->Idsuccursale, 403);
            return $next($request);
        });
    }

    private function fields(Request $request, bool $create, ?Course $course = null): array
    {
        $required = $create ? 'required' : 'sometimes|required';
        $data = $request->validate([
            'nomCourse' => "$required|string|max:50",
            'type_course' => 'sometimes|in:passager,colis,mixte',
            'Iditinerary' => 'nullable|integer|exists:itineraries,Iditinerary',
            'departureTime' => 'nullable|date', 'arrivalTime' => 'nullable|date',
            'passengers' => 'sometimes|integer|min:0',
            'load' => 'nullable|string|max:255',
            'poids_total' => 'nullable|numeric|min:0',
            'AdresseDepart' => "$required|string|max:50",
            'AdresseArrive' => "$required|string|max:50",
            'LatitudeDepart' => "$required|numeric|between:-90,90",
            'LongitudeDepart' => "$required|numeric|between:-180,180",
            'LatitudeArrivee' => "$required|numeric|between:-90,90",
            'LongitudeArrive' => "$required|numeric|between:-180,180",
            'Distance_Km' => "$required|numeric|min:0.01",
            'PrixEstime' => "$required|numeric|min:0|max:9999999999999.99|decimal:0,2",
            'PrixReel' => 'sometimes|numeric|min:0|max:9999999999999.99|decimal:0,2',
            'Idclient' => 'sometimes|integer|exists:clients,Idclient',
            'Idchauffeur' => "$required|integer|exists:chauffeurs,Idchauffeur",
            'Idvehicule' => 'nullable|integer|exists:vehicules,Idvehicule',
            'Idsuccursale_arrivee' => 'sometimes|required|integer',
            'Idsuccursale' => 'nullable|integer|exists:succursales,Idsuccursale',
            'statut_enum' => $create ? 'sometimes|in:en_attente,en_cours' : 'sometimes|in:en_attente,en_cours,termine,annulee',
            'paye_a' => 'sometimes|in:chauffeur,agence',
        ]);
        foreach (['departureTime', 'arrivalTime'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = \Illuminate\Support\Carbon::parse($data[$key])->setTimezone(config('app.timezone'));
            }
        }
        $start = array_key_exists('departureTime', $data) ? $data['departureTime'] : $course?->departureTime;
        $end = array_key_exists('arrivalTime', $data) ? $data['arrivalTime'] : $course?->arrivalTime;
        abort_if($end && (!$start || $end->lte($start)), 422, 'L’arrivée prévue doit suivre le départ prévu.');
        return $data;
    }

    private function checkLinks(array $data, int $agency, ?int $branch): void
    {
        if (isset($data['Idclient'])) {
            abort_unless(\App\Models\Client::whereKey($data['Idclient'])->where('Idagence', $agency)->exists(), 422, 'Client hors agence.');
        }
        if (isset($data['Iditinerary'])) {
            abort_unless(\App\Models\Itinerary::whereKey($data['Iditinerary'])->where('Idagence', $agency)
                ->forBranch($branch)->exists(), 422, 'Itinéraire hors périmètre.');
        }
    }

    private function agency(Request $request): int
    {
        $agency = $request->user()->role_enum === 'superAdmin'
            ? $request->validate(['Idagence' => 'required|integer|exists:agences,Idagence'])['Idagence']
            : $request->user()->Idagence;
        return $agency;
    }

    public function branches(Request $request)
    {
        return ['data' => Succursale::where('Idagence', $this->agency($request))->orderBy('nom')
            ->get(['Idsuccursale', 'nom', 'ville'])];
    }

    public function createClient(Request $request)
    {
        $data = $request->validate(['nomClient' => 'required|string|max:50', 'telephoneClient' => 'required|string|max:50']);
        $client = Client::firstOrCreate($data + ['Idagence' => $this->agency($request)],
            ['Idutilisateur' => $request->user()->id, 'DateInscription' => now(), 'typeClient_ENUM' => 'particulier']);
        return ['data' => $client->only('Idclient', 'nomClient', 'telephoneClient')];
    }

    private function stops(array $data): void
    {
        $from = $data['Idsuccursale'] ?? null;
        $to = $data['Idsuccursale_arrivee'] ?? null;
        abort_unless($from && $to, 422, 'Sélectionnez les succursales de départ et d’arrivée.');
        abort_unless(Succursale::where('Idagence', $data['Idagence'])->whereIn('Idsuccursale', [$from, $to])->count() === 2,
            422, 'Choisissez deux succursales distinctes de la même agence.');
        if (isset($data['Iditinerary'])) {
            $line = \App\Models\Itinerary::where('Idagence', $data['Idagence'])->lockForUpdate()->findOrFail($data['Iditinerary']);
            abort_if(($line->Idsuccursale_depart && $line->Idsuccursale_depart != $from)
                || ($line->Idsuccursale_arrivee && $line->Idsuccursale_arrivee != $to), 422,
                'Les succursales ne correspondent pas à l’itinéraire.');
        }
    }

    public function signal(Request $request, int $id)
    {
        $user = $request->user();
        abort_unless($user->role_enum === 'chauffeur', 403);
        $input = $request->validate(['etape' => 'required|in:depart,arrivee,passage',
            'Idsuccursale' => 'required_if:etape,passage|integer|min:1']);
        $step = $input['etape'];
        return DB::transaction(function () use ($user, $step, $id, $input) {
            $course = Course::where('Idagence', $user->Idagence)->where('Idchauffeur', $user->chauffeur?->Idchauffeur ?? 0)
                ->lockForUpdate()->findOrFail($id);
            if ($step === 'passage') {
                $history = $course->passages ?? [];
                $next = $course->itinerary?->etapes[count($history)] ?? null;
                abort_unless($course->statut_enum === 'en_cours' && !$course->arrivee_signale_le
                    && $next && $next['Idsuccursale'] == $input['Idsuccursale'],
                    409, 'Passage indisponible. Actualisez la course et vérifiez la prochaine étape.');
                $history[] = ['Idsuccursale' => $next['Idsuccursale'], 'le' => now()->toISOString()];
                $course->passages = $history;
                $course->save();
                return ['data' => ['passages' => $history]];
            }
            $key = $step.'_signale_le';
            abort_if($course->$key || $course->statut_enum !== ($step === 'depart' ? 'en_attente' : 'en_cours'),
                409, 'Étape déjà signalée ou non disponible. Vérifiez la confirmation du départ.');
            Inbox::trip($course, $step === 'depart' ? 'Départ signalé' : 'Arrivée signalée', true);
            $course->$key = now();
            $course->save();
            return ['data' => [$key => $course->$key]];
        });
    }

    public function clients(Request $request)
    {
        $user = $request->user();
        $agency = $user->role_enum === 'superAdmin' ? $request->integer('Idagence') : $user->Idagence;
        abort_unless($agency, 422, 'Agence obligatoire.');
        return ['data' => \App\Models\Client::where('Idagence', $agency)->orderBy('nomClient')
            ->get(['Idclient', 'nomClient', 'telephoneClient'])];
    }

    private function amounts($price, Chauffeur $driver, ?Vehicule $vehicle): array
    {
        $partner = $driver->type_contrat === 'adherent';
        $private = $vehicle?->proprietaire_type === 'chauffeur';
        $fee = $partner ? $price * (($driver->commission ?? 10) / 100) : 0;
        $fee = round($fee + ($private ? ($vehicle->commission_fixe_course ?? 0) : 0), 2);
        abort_if($fee < 0 || $fee > $price, 422, 'Commission incompatible avec le prix réel.');
        $agency = ($partner || $private) ? $fee : $price;
        return ['frais_fret' => $fee, 'montant_agence' => $agency, 'montant_chauffeur' => round($price - $agency, 2)];
    }

    private function checkCapacity(?Vehicule $vehicle, int $count, float $weight): void
    {
        if ($vehicle) {
            abort_if($count > ($vehicle->CapacitePassagers ?? $vehicle->Capacite), 422, 'Capacité passagers dépassée.');
            abort_if($vehicle->CapacitePoids > 0 && $weight > $vehicle->CapacitePoids, 422, 'Charge maximale dépassée.');
        }
    }

    private function settle(Course $course, Request $request): void
    {
        $request->validate(['part_confirmee' => 'sometimes|numeric|min:0']);
        abort_if($request->has('part_confirmee') && $request->part_confirmee != $course->montant_agence,
            409, 'Le montant a changé. Rechargez la course.');
        if ($course->montant_agence <= 0 || $course->transactions()->where(fn ($q) =>
            $q->whereIn('Type_Transaction_Enum', ['course', 'colis'])
                ->orWhere(fn ($q) => $q->where('Type_Transaction_Enum', 'autre')
                    ->where('description', 'like', 'Frais de suivi%')))->exists()) {
            return;
        }
        $payment = $request->validate(['mode_paiement' => 'sometimes|in:especes,carte_bancaire,m_pesa,orange_money,airtel_money']);
        $course->transactions()->create([
            'montant' => $course->montant_agence, 'devise' => 'CDF',
            'mode_paiement_Enum' => $payment['mode_paiement'] ?? 'especes',
            'Type_Transaction_Enum' => $course->type_course === 'colis' ? 'colis' : 'course',
            'Date_Paiement' => now(), 'Idagence' => $course->Idagence, 'Idsuccursale' => $course->Idsuccursale,
            'description' => 'Part agence · '.$course->nomCourse,
        ]);
    }

    private function parcels(Request $request, Course $course): void
    {
        $data = $request->validate(['colis_ids' => 'required|array|min:1', 'colis_ids.*' => 'integer|distinct']);
        $course->attachParcels($data['colis_ids']);
    }

    public function index(Request $request)
    {
        try {
            $user = $request->user();
            
            $query = Course::query()->with(['origine:Idsuccursale,nom', 'destination:Idsuccursale,nom', 'chauffeur:Idchauffeur,nomChauffeur,telephone', 'client', 'vehicule', 'itinerary', 'passagers.colis']);

            // Filtrage par agence
            if ($user->role_enum !== 'superAdmin') {
                $query->where('Idagence', $user->Idagence);
                if ($user->role_enum === 'adminSuccursale' && !$user->Idsuccursale) {
                    return response()->json(['message' => 'Aucune succursale affectée'], 403);
                }
                
                // Restriction par succursale si l'utilisateur y est rattaché
                if ($user->role_enum === 'chauffeur') {
                    $query->where('Idchauffeur', $user->chauffeur?->Idchauffeur ?? 0);
                } elseif ($user->role_enum === 'adminSuccursale') {
                    $query->where(fn ($q) => $q->where('Idsuccursale', $user->Idsuccursale)
                        ->orWhere('Idsuccursale_arrivee', $user->Idsuccursale));
                } elseif ($user->Idsuccursale) {
                    $query->where('Idsuccursale', $user->Idsuccursale);
                }
            }

            // Filtres optionnels
            if ($request->has('statut')) {
                $query->where('statut_enum', $request->statut);
            }

            if ($request->has('chauffeur_id')) {
                $query->where('Idchauffeur', $request->chauffeur_id);
            }

            if ($user->role_enum === 'chauffeur') {
                $query->without(['passagers', 'passagers.colis']);
            }
            if ($request->filled('q')) {
                $term = mb_substr(trim($request->string('q')), 0, 100);
                $query->where(function ($q) use ($term) {
                    foreach (['nomCourse','AdresseDepart','AdresseArrive'] as $column) {
                        $q->orWhere($column, 'like', '%'.$term.'%');
                    }
                    if (ctype_digit(ltrim($term,'#'))) $q->orWhere('Idcource', (int) ltrim($term,'#'));
                });
            }
            if ($request->boolean('compact')) {
                $query->setEagerLoads([])->select(['Idcource','type_course','nomCourse','AdresseDepart',
                    'AdresseArrive','statut_enum','PrixReel','Distance_Km','departureTime','arrivalTime',
                    'depart_signale_le','depart_confirme_le','arrivee_signale_le','arrivee_confirme_le']);
            }
            $courses = $query->latest('departureTime')->latest('Idcource')->paginate(20);

            return response()->json([
                'success' => true,
                'data' => $courses
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Création d'une nouvelle course
     */
    public function store(Request $request)
    {
        return DB::transaction(function () use ($request) {
            $user = $request->user();

            $data = $this->fields($request, true);
            abort_if($user->role_enum === 'dispatcher' && ($data['statut_enum'] ?? null) === 'en_cours', 403);
            if ($user->role_enum === 'superAdmin') {
                $data += $request->validate(['Idagence' => 'required|integer|exists:agences,Idagence']);
            }
            $data += ['statut_enum' => 'en_attente', 'PrixReel' => $data['PrixEstime'], 'type_course' => 'passager'];
            
            // Forcer l'Idagence si non superAdmin
            if ($user->role_enum !== 'superAdmin') {
                $data['Idagence'] = $user->Idagence;
                if ($user->Idsuccursale) {
                    $data['Idsuccursale'] = $user->Idsuccursale;
                }
            }

            if (isset($data['Idsuccursale']) && !\App\Models\Succursale::whereKey($data['Idsuccursale'])
                ->where('Idagence', $data['Idagence'])->exists()) {
                return response()->json(['message' => 'Succursale hors agence'], 422);
            }

            if (isset($data['Iditinerary']) && !isset($data['Idsuccursale'])) {
                $line = \App\Models\Itinerary::where('Idagence', $data['Idagence'])->lockForUpdate()->findOrFail($data['Iditinerary']);
                $data['Idsuccursale'] = $line->Idsuccursale ?? $line->Idsuccursale_depart;
            }
            if (in_array($user->role_enum, ['adminAgence', 'adminSuccursale']) || isset($data['Idsuccursale_arrivee'])) {
                $this->stops($data);
            }
            $chauffeur = $this->availableDriver($data['Idchauffeur'], $data['Idagence'], $data['Idsuccursale'] ?? null);
            $this->checkLinks($data, $data['Idagence'], $data['Idsuccursale'] ?? null);
            if (empty($data['Idclient']) && $request->hasAny(['nomClient', 'telephoneClient'])) {
                $contact = $request->validate(['nomClient' => 'required|string|max:50', 'telephoneClient' => 'required|string|max:50']);
                $data['Idclient'] = \App\Models\Client::firstOrCreate($contact + ['Idagence' => $data['Idagence']],
                    ['Idutilisateur' => $user->id, 'DateInscription' => now(), 'typeClient_ENUM' => 'particulier'])->Idclient;
            }
            if (empty($data['Idclient'])) {
                $client = \App\Models\Client::firstOrCreate(
                    [
                        'Idutilisateur' => $user->id,
                        'nomClient' => 'Client comptoir',
                        'Idagence' => $data['Idagence'] ?? $user->Idagence,
                    ],
                    [
                        'telephoneClient' => 'N/A',
                        'DateInscription' => now(),
                        'typeClient_ENUM' => 'particulier',
                    ]
                );
                $data['Idclient'] = $client->Idclient;
            }

            $vehicule = isset($data['Idvehicule']) ? $this->availableVehicle($data['Idvehicule'], $data['Idagence'], $data['Idsuccursale'] ?? null) : null;
            $this->checkCapacity($vehicule, $data['passengers'] ?? 0, $data['poids_total'] ?? 0);
            $data += $this->amounts($data['PrixReel'], $chauffeur, $vehicule);
            $data['paye_a'] ??= $data['type_course'] === 'colis' ? 'agence' : 'chauffeur';
            $course = Course::create($data);
            Inbox::assignment($course);
            if ($course->statut_enum === 'en_cours') {
                $course->depart_confirme_le = now();
                $course->depart_confirme_par = $user->id;
                $course->save();
                $vehicule?->update(['statut_enum' => 'en_mission']);
                $chauffeur->update(['statut_Enum' => 'en_course']);
            }

            if ($request->filled('colis_ids')) {
                $this->parcels($request, $course);
            }

            return response()->json([
                'success' => true,
                'message' => 'Course créée avec succès',
                'data' => $course
            ], 201);
        });
    }

    /**
     * Affichage d'une course spécifique
     */
    public function show($id)
    {
        try {
            $user = \Illuminate\Support\Facades\Auth::user();
            $course = Course::with(['origine:Idsuccursale,nom', 'destination:Idsuccursale,nom', 'chauffeur:Idchauffeur,nomChauffeur,telephone', 'client', 'vehicule', 'colis', 'transactions', 'passagers.colis', 'itinerary'])->findOrFail($id);

            // Vérification des droits d'accès
            $driver = $user->role_enum === 'chauffeur';
            $allowed = $driver ? ($course->Idchauffeur && $course->Idchauffeur === $user->chauffeur?->Idchauffeur)
                : (!$user->Idsuccursale || $course->Idsuccursale === $user->Idsuccursale
                    || ($user->role_enum === 'adminSuccursale' && $course->Idsuccursale_arrivee === $user->Idsuccursale));
            if ($user->role_enum !== 'superAdmin' && ($course->Idagence !== $user->Idagence || !$allowed)) {
                return response()->json(['message' => 'Accès non autorisé'], 403);
            }
            if ($driver) {
                $course->unsetRelation('transactions');
            }

            $course->capacite_sieges = $course->seatLimit();
            if ($driver) {
                $course->unsetRelation('colis')->unsetRelation('passagers');
            }
            return response()->json([
                'success' => true,
                'data' => $course
            ]);

        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => 'Course non trouvée'], 404);
        }
    }

    /**
     * Mise à jour d'une course
     */
    public function update(Request $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $user = Auth::user();
            $course = Course::lockForUpdate()->findOrFail($id);

            // Vérification des droits d'accès
            $arrival = $request->input('statut_enum') === 'termine';
            $responsible = $arrival ? ($course->Idsuccursale_arrivee ?? $course->Idsuccursale) : $course->Idsuccursale;
            if ($user->role_enum !== 'superAdmin') {
                abort_if($course->Idagence !== $user->Idagence || ($user->Idsuccursale && $responsible !== $user->Idsuccursale), 403);
                if ($user->Idsuccursale && $arrival && $course->Idsuccursale_arrivee) {
                    abort_if($user->role_enum !== 'adminSuccursale' || array_diff(array_keys($request->all()),
                        ['statut_enum', 'part_confirmee', 'mode_paiement']), 403);
                }
            }

            abort_if(in_array($course->statut_enum, ['termine', 'annulee']), 409, 'Course clôturée.');
            $data = $this->fields($request, false, $course);
            $status = $data['statut_enum'] ?? $course->statut_enum;
            abort_if($user->role_enum === 'dispatcher' && $status !== $course->statut_enum && in_array($status, ['en_cours', 'termine']), 403);
            if ($course->depart_signale_le && $course->statut_enum === 'en_attente') {
                abort_if(array_diff(array_keys($data), ['statut_enum', 'PrixReel', 'paye_a']), 409, 'Départ déjà signalé.');
            }
            if (array_intersect(['Idsuccursale', 'Idsuccursale_arrivee', 'Iditinerary'], array_keys($data)) && ($course->Idsuccursale_arrivee || isset($data['Idsuccursale_arrivee']))) {
                $this->stops($data + $course->getAttributes());
            }
            if ($request->boolean('appliquer_fret')) {
                $items = $course->colis()->get();
                abort_if($course->type_course !== 'colis' || $course->statut_enum !== 'en_attente' ||
                    $items->isEmpty() || $items->contains(fn ($p) => $p->devise !== 'CDF' || $p->prix === null || !$p->reference),
                    409, 'Le total requiert des colis en CDF sans encaissement antérieur.');
                $total = $items->sum(fn ($p) => (int) round($p->prix * 100));
                abort_if(!isset($data['PrixReel']) || round($data['PrixReel'] * 100) != $total,
                    409, 'Le fret a changé. Vérifiez le total.');
            }
            if ($request->boolean('appliquer_billets')) {
                $rows = $course->passagers()->whereNull('annule_le')->get();
                abort_if($course->type_course !== 'passager' || $course->statut_enum !== 'en_attente' ||
                    $rows->isEmpty() || $rows->contains(fn ($p) => !$p->billet || $p->devise !== 'CDF' || $p->tarif_unitaire === null),
                    409, 'Vérifiez les billets avant de modifier le prix.');
                $total = $rows->sum(fn ($p) => (int) round($p->tarif_unitaire * 100) * $p->nombre_sieges);
                abort_if(!isset($data['PrixReel']) || round($data['PrixReel'] * 100) != $total,
                    409, 'La liste des billets a changé. Vérifiez le nouveau total.');
            }
            abort_if(($course->statut_enum === 'en_attente' && $status === 'termine') ||
                ($course->statut_enum === 'en_cours' && $status === 'en_attente'), 409, 'Transition impossible.');
            if ($course->statut_enum === 'en_cours') {
                abort_if(array_diff(array_keys($data), ['statut_enum', 'PrixReel', 'paye_a']), 409, 'Affectations verrouillées pendant la course.');
            }
            if ($user->Idsuccursale && $user->role_enum !== 'superAdmin') {
                unset($data['Idsuccursale']);
            }
            if (isset($data['Idsuccursale']) && !\App\Models\Succursale::whereKey($data['Idsuccursale'])
                ->where('Idagence', $course->Idagence)->exists()) {
                return response()->json(['message' => 'Succursale hors agence'], 422);
            }

            $branch = array_key_exists('Idsuccursale', $data) ? $data['Idsuccursale'] : $course->Idsuccursale;
            if (isset($data['Iditinerary']) && !$branch && $course->Iditinerary != $data['Iditinerary']) {
                $line = \App\Models\Itinerary::where('Idagence', $course->Idagence)->lockForUpdate()->findOrFail($data['Iditinerary']);
                $branch = $data['Idsuccursale'] = $line->Idsuccursale ?? $line->Idsuccursale_depart;
            }
            if ($status !== 'annulee') {
                $this->checkLinks($data + $course->getAttributes(), $course->Idagence, $branch);
            }
            $previous = $course->Idchauffeur;
            $driverId = (int) ($data['Idchauffeur'] ?? $previous);
            $wasActive = $course->statut_enum === 'en_cours';
            $active = ($data['statut_enum'] ?? $course->statut_enum) === 'en_cours';
            if ($driverId !== $previous || ($active && !$wasActive) || $branch != $course->Idsuccursale) {
                $next = $this->availableDriver($driverId, $course->Idagence, $branch);
                if ($active) {
                    $next->update(['statut_Enum' => 'en_course']);
                }
            }
            $oldVehicle = $course->Idvehicule;
            $vehicleId = (int) (array_key_exists('Idvehicule', $data) ? $data['Idvehicule'] : $oldVehicle);
            $changed = $vehicleId !== (int) $oldVehicle;
            abort_if($wasActive && $branch != $course->Idsuccursale, 409, 'Course en cours.');
            if ($vehicleId && ($changed || ($active && !$wasActive) || $branch != $course->Idsuccursale)) {
                $vehicle = $this->availableVehicle($vehicleId, $course->Idagence, $branch);
                if ($active) {
                    $vehicle->update(['statut_enum' => 'en_mission']);
                }
            }
            if ($status !== 'annulee') {
                $selected = $vehicleId ? ($vehicle ?? Vehicule::findOrFail($vehicleId)) : null;
                $bookings = $course->passagers()->whereNull('annule_le');
                $reserved = (int) (clone $bookings)->sum('nombre_sieges');
                $limit = $selected?->CapacitePassagers ?? $selected?->Capacite ?? $data['passengers'] ?? $course->passengers;
                if ($reserved) {
                    $highest = (clone $bookings)->get(['sieges'])->flatMap(fn ($p) => $p->sieges ?? [])->max();
                    abort_if($highest > $limit, 409, 'Un siège réservé dépasse la nouvelle capacité.');
                }
                abort_if($reserved && (($data['type_course'] ?? $course->type_course) === 'colis' || $reserved > $limit),
                    409, 'Des places sont déjà réservées pour cette course.');
                abort_if($active && !$wasActive && $bookings->whereNull('billet')->whereNotNull('tarif_unitaire')->exists(),
                    409, 'Émettez ou annulez les réservations en attente avant le départ.');
                $this->checkCapacity($selected, $data['passengers'] ?? $course->passengers ?? 0,
                    max($data['poids_total'] ?? $course->poids_total ?? 0, $course->colis()->sum('Poids')));
                abort_if($branch != $course->Idsuccursale && $course->colis()->exists(), 409, 'Des colis sont déjà affectés.');
                if ($changed || $driverId !== $previous || (isset($data['PrixReel']) && $data['PrixReel'] != $course->PrixReel)) {
                    $data += $this->amounts($data['PrixReel'] ?? $course->PrixReel, $next ?? $course->chauffeur, $selected);
                }
            }
            if ($active && !$wasActive) {
                $course->colis()->where('colis.statut_enum', 'enregistre')->update(['statut_enum' => 'en_transit']);
            }
            if ($status === 'annulee') {
                $course->releaseParcels();
                abort_if($course->passagers()->whereNotNull('tarif_unitaire')->where('tarif_paye', '>', 0)->exists(),
                    409, 'Remboursez les billets avant d’annuler la course.');
                $course->passagers()->whereNull('annule_le')->update(['annule_le' => now()]);
            }
            $course->fill($data);
            if ($previous !== $driverId && $status === 'en_attente') {
                Inbox::assignment($course);
            }
            if ($course->isDirty('statut_enum')) {
                Inbox::trip($course, match ($status) {
                    'en_cours'=>'Départ confirmé', 'termine'=>'Arrivée confirmée', 'annulee'=>'Course annulée',
                });
            }
            if (!$wasActive && $active) {
                $course->depart_confirme_le = now();
                $course->depart_confirme_par = $user->id;
            }
            if ($status === 'termine') {
                if ($wasActive && $course->isDirty('statut_enum') && $vehicleId) {
                    $distance = $course->Distance_Km ?: $course->itinerary?->distance_km_estimee;
                    if ($distance > 0) {
                        Vehicule::whereKey($vehicleId)->increment('km_estimes', (float) $distance);
                    }
                }
                $course->arrivee_confirme_le = now();
                $course->arrivee_confirme_par = $user->id;
                $driver = Chauffeur::lockForUpdate()->findOrFail($course->Idchauffeur);
                $course->terminee_le = $course->arrivee_confirme_le;
                $course->commission_salarie = $driver->type_contrat === 'salarie'
                    ? round((float) $course->montant_agence * (float) $driver->commission / 100, 2) : null;
            }
            $course->save();
            if ($status === 'termine') {
                $this->settle($course, $request);
                if ($course->Idsuccursale_arrivee) {
                    $received = $course->colis()->where('colis.statut_enum', 'en_transit')->update([
                        'Idsuccursale_reception' => $course->Idsuccursale_arrivee,
                        'recu_le' => $course->arrivee_confirme_le,
                    ]);
                    Inbox::parcels($course, $received);
                }
                $driver->refreshCourseTotals();
                $driver->save();
            }
            if ($wasActive && (!$active || $changed)) {
                $this->releaseVehicle($oldVehicle);
            }
            if ($wasActive && (!$active || $driverId !== $previous)) {
                Chauffeur::whereKey($previous)->where('statut_Enum', 'en_course')->update(['statut_Enum' => 'dispo']);
            }

            return response()->json([
                'success' => true,
                'message' => 'Course mise à jour',
                'data' => $course
            ]);
        });
    }

    /**
     * Annulation d'une course
     */
    public function destroy($id)
    {
        return DB::transaction(function () use ($id) {
            $user = Auth::user();
            $course = Course::lockForUpdate()->findOrFail($id);

            if ($user->role_enum !== 'superAdmin' && ($course->Idagence !== $user->Idagence
                || ($user->Idsuccursale && $course->Idsuccursale !== $user->Idsuccursale))) {
                return response()->json(['message' => 'Accès non autorisé'], 403);
            }

            abort_if(in_array($course->statut_enum, ['termine', 'annulee']), 409, 'Course clôturée.');
            if ($course->statut_enum === 'en_cours') {
                Chauffeur::whereKey($course->Idchauffeur)->where('statut_Enum', 'en_course')->update(['statut_Enum' => 'dispo']);
            }
            abort_if($course->passagers()->whereNotNull('tarif_unitaire')->where('tarif_paye', '>', 0)->exists(),
                409, 'Remboursez les billets avant d’annuler la course.');
            $course->passagers()->whereNull('annule_le')->update(['annule_le' => now()]);
            $course->releaseParcels();
            $course->statut_enum = 'annulee';
            Inbox::trip($course, 'Course annulée');
            $course->save();
            $this->releaseVehicle($course->Idvehicule);

            return response()->json([
                'success' => true,
                'message' => 'Course annulée avec succès'
            ]);
        });
    }

    /**
     * Associer des colis à une course
     */
    public function attacherColis(Request $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $user = $request->user();
            $course = Course::lockForUpdate()->findOrFail($id);
            abort_if($user->role_enum !== 'superAdmin' && ($course->Idagence !== $user->Idagence ||
                ($user->Idsuccursale && $course->Idsuccursale !== $user->Idsuccursale)), 403);
            abort_if(in_array($course->statut_enum, ['termine', 'annulee']), 409, 'Course clôturée.');
            abort_unless($course->statut_enum === 'en_attente', 409, 'Course déjà partie.');
            $this->parcels($request, $course);
            return ['success' => true, 'data' => $course->load('colis')];
        });
    }
}
