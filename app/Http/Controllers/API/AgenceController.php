<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Agence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use App\Models\Abonnement;

class AgenceController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth:sanctum')->except(['registerFull']);
        $this->middleware('role:superAdmin')->only(['index', 'show', 'store', 'update', 'destroy', 'toggleStatus', 'updatePlan']);
    }

    
    public function index(Request $request)
    {
        $filters = $request->validate([
            'statut_enum' => 'nullable|in:actif,suspendu,ferme',
            'plan_enum' => 'nullable|in:starter,business,enterprise',
            'q' => 'nullable|string|max:100',
        ]);
        $query = Agence::query();
        foreach (['statut_enum', 'plan_enum'] as $key) {
            if (isset($filters[$key])) {
                $query->where($key, $filters[$key]);
            }
        }
        if (isset($filters['q'])) {
            $like = '%'.$filters['q'].'%';
            $query->where(fn ($q) => $q->where('nom', 'like', $like)
                ->orWhere('email', 'like', $like)->orWhere('telephone', 'like', $like));
        }

        return $query->orderByDesc('Idagence')->paginate(10)->withQueryString();
    }

    public function show($id)
    {
        $agency = Agence::withCount(['succursales', 'vehicules', 'chauffeurs', 'courses'])->findOrFail($id);
        $agency->setRelation('administrateurs', $agency->users()->where('role_enum', 'adminAgence')
            ->get(['id', 'name', 'email', 'est_actif']));

        return response()->json($agency);
    }

    private function agencyData(Request $request, ?Agence $agency = null): array
    {
        $required = $agency ? 'sometimes|required' : 'required';
        $data = $request->validate([
            'nom' => "$required|string|max:50",
            'slug' => [...explode('|', $required), 'string', 'max:50', Rule::unique('agences')->ignore($agency)],
            'email' => [...explode('|', $required), 'email', 'max:50', Rule::unique('agences')->ignore($agency)],
            'telephone' => "$required|string|max:20",
            'adresse' => 'nullable|string|max:50',
            'logo_url' => 'nullable|string|max:50',
            'plan_enum' => 'sometimes|required|in:starter,business,enterprise',
            'statut_enum' => 'sometimes|required|in:actif,suspendu,ferme',
            'ExpirationDate' => 'nullable|date',
            'IdAbonnement' => 'nullable|integer|exists:abonnements,IdAbonnement',
        ], [
            'email.unique' => 'Cette adresse e-mail est déjà utilisée.',
            'slug.unique' => 'Cet identifiant est déjà utilisé. Choisissez un autre identifiant.',
        ]);

        if (!$agency || isset($data['plan_enum']) || isset($data['IdAbonnement'])) {
            $plan = $data['plan_enum'] ?? $agency?->plan_enum ?? 'starter';
            $subscription = Abonnement::where('slug', $plan)->first();
            if (isset($data['IdAbonnement']) && (int) $data['IdAbonnement'] !== $subscription?->getKey()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'IdAbonnement' => 'L’abonnement ne correspond pas à la formule.',
                ]);
            }
            if ($agency && $agency->plan_enum !== $plan && $subscription) {
                foreach ($agency->consumption() as $key => $count) {
                    if ($count > $subscription->{'max_'.$key}) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'plan_enum' => "La formule ne couvre pas les $count $key déjà enregistrés.",
                        ]);
                    }
                }
            }
            $data['plan_enum'] = $plan;
            $data['IdAbonnement'] = $subscription?->getKey();
        }

        return $data;
    }

    public function store(Request $request)
    {
        $agency = Agence::create($this->agencyData($request));

        return response()->json(['message' => 'Agence créée', 'agence' => $agency->refresh()], 201);
    }

    public function registerFull(Request $request)
    {
        $validator = Validator::make($request->all(), [
            // Agence
            'agence_nom' => 'required|string|max:100',
            'agence_slug' => 'nullable|string|max:100|unique:agences,slug',
            'agence_email' => 'required|email|unique:agences,email',
            'agence_telephone' => 'required|string|max:20',
            'agence_adresse' => 'nullable|string|max:255',
            
            // Admin
            'admin_name' => 'required|string|max:255',
            'admin_email' => 'required|email|unique:users,email',
            'admin_password' => 'required|min:6',
            'admin_telephone' => 'required|string|max:20',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        try {
            return \Illuminate\Support\Facades\DB::transaction(function () use ($request) {
                // Générer le slug si non fourni
                $slug = $request->agence_slug ?: \Illuminate\Support\Str::slug($request->agence_nom);
                
                // S'assurer que le slug est unique (si généré)
                $originalSlug = $slug;
                $count = 1;
                while (\App\Models\Agence::where('slug', $slug)->exists()) {
                    $slug = $originalSlug . '-' . $count++;
                }

                // 1. Créer l'agence
                $agence = Agence::create([
                    'nom' => $request->agence_nom,
                    'slug' => $slug,
                    'email' => $request->agence_email,
                    'telephone' => $request->agence_telephone,
                    'adresse' => $request->agence_adresse,
                    'plan_enum' => 'starter',
                    'IdAbonnement' => Abonnement::where('slug', 'starter')->value('IdAbonnement'),
                    'statut_enum' => 'actif',
                ]);

                // 2. Créer l'administrateur
                $admin = \App\Models\User::create([
                    'name' => $request->admin_name,
                    'email' => $request->admin_email,
                    'password' => \Illuminate\Support\Facades\Hash::make($request->admin_password),
                    'telephone' => $request->admin_telephone,
                    'role_enum' => 'adminAgence',
                    'Idagence' => $agence->Idagence,
                    'est_actif' => true,
                ]);

                return response()->json([
                    'message' => 'Agence et administrateur créés avec succès',
                    'agence' => $agence,
                    'admin' => $admin,
                    'token' => $admin->createToken('auth_token')->plainTextToken,
                ], 201);
            });
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Erreur lors de la création',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    // Modifier une agence (super_admin uniquement)
    public function update(Request $request, $id)
    {
        $agency = Agence::findOrFail($id);
        DB::transaction(fn () => $agency->applyPlan($this->agencyData($request, $agency)));

        return response()->json(['message' => 'Agence modifiée', 'agence' => $agency]);
    }

    public function getCurrentAgency(Request $request)
    {
        try {
            $user = $request->user();
            if (!$user->Idagence) {
                return response()->json([
                    'success' => true,
                    'data' => null,
                    'message' => 'Aucune agence associée'
                ]);
            }

            $agence = Agence::with('succursales')->findOrFail($user->Idagence);

            return response()->json([
                'success' => true,
                'data' => $agence
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    public function updateSettings(Request $request)
    {
        try {
            $user = $request->user();
            if ($user->role_enum !== 'adminAgence' && $user->role_enum !== 'superAdmin') {
                return response()->json(['message' => 'Accès non autorisé'], 403);
            }

            $agence = Agence::findOrFail($user->Idagence);
            
            $validator = Validator::make($request->all(), [
                'nomAgence' => 'sometimes|string|max:255',
                'nom' => 'sometimes|string|max:255',
                'adresse' => 'sometimes|string',
                'telephone' => 'sometimes|string',
                'email' => 'sometimes|email',
                'config_prix_km' => 'nullable|numeric',
                'config_frais_adhesion' => 'nullable|numeric',
                'config_commission_defaut' => 'nullable|numeric',
                'logo_url' => 'nullable|string',
                'couleur_primaire' => 'nullable|string|max:20',
            ]);

            if ($validator->fails()) {
                return response()->json(['errors' => $validator->errors()], 422);
            }

            $data = $validator->validated();
            if (isset($data['nomAgence'])) {
                $data['nom'] = $data['nomAgence'];
                unset($data['nomAgence']);
            }

            $agence->update($data);

            return response()->json([
                'success' => true,
                'message' => 'Paramètres de l\'agence mis à jour',
                'data' => $agence
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * Activer/Suspendre une agence (super_admin uniquement)
     */
    public function toggleStatus(Request $request, $id)
    {
        try {
            $agence = Agence::findOrFail($id);
            
            if ($agence->statut_enum === 'actif') {
                $agence->statut_enum = 'suspendu';
                $message = "Agence suspendue";
            } else {
                $agence->statut_enum = 'actif';
                $message = "Agence activée";
            }
            
            $agence->save();

            return response()->json([
                'message' => $message,
                'agence' => $agence
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * Mettre à jour le plan et l'expiration d'une agence
     */
    public function updatePlan(Request $request, $id)
    {
        $request->validate(['plan_enum' => 'required|in:starter,business,enterprise']);
        $agency = Agence::findOrFail($id);
        DB::transaction(fn () => $agency->applyPlan(array_intersect_key($this->agencyData($request, $agency),
            array_flip(['plan_enum', 'ExpirationDate', 'IdAbonnement']))));

        return response()->json(['message' => 'Formule modifiée', 'agence' => $agency]);
    }

    public function destroy($id)
    {
        return DB::transaction(function () use ($id) {
            $agency = Agence::lockForUpdate()->findOrFail($id);
            // Ces relations ont notamment des suppressions en cascade.
            foreach (['users', 'succursales', 'itineraries', 'passagers', 'transactions_finances',
                'vehicules', 'chauffeurs', 'courses', 'clients', 'colis', 'depenses', 'notifications'] as $table) {
                if (DB::table($table)->where('Idagence', $id)->exists()) {
                    return response()->json(['message' => 'Cette agence contient des données liées. Fermez-la pour conserver son historique.'], 409);
                }
            }
            $agency->delete();

            return response()->json(['message' => 'Agence supprimée']);
        });
    }
}
