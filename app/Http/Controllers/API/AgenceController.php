<?php

namespace App\Http\Controllers\API;

use App\Services\RecordHistory;

use App\Http\Controllers\Controller;
use App\Models\Agence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use App\Models\Abonnement;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use App\Models\User;

class AgenceController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth:sanctum')->except(['registerFull', 'registrationCode']);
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

    public function show(Request $request, $id)
    {
        $agency = Agence::withCount(['succursales', 'vehicules', 'chauffeurs', 'courses'])->findOrFail($id);
        if ($request->rubrique === 'courses') {
            return RecordHistory::courses($request, DB::table('courses')->where('Idagence', $agency->getKey()));
        }
        if ($request->rubrique === 'administrateurs') {
            return RecordHistory::page($request, $agency->users()->where('role_enum', 'adminAgence')
                ->select('id','name','email','est_actif')->latest('id'));
        }
        if ($request->rubrique === 'apercu') {
            return response()->json($agency);
        }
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

    private function registrationKey(string $email): string
    {
        return 'agency-signup:'.hash('sha256', $email);
    }

    public function registrationCode(Request $request)
    {
        $email = Str::lower(trim($request->validate(['admin_email'=>'required|string|email|max:255'])['admin_email']));
        \App\Services\CodeMail::ensureAvailable();
        $plan = Abonnement::where('slug', 'starter')->first();
        abort_unless($plan, 503, 'Offre Starter indisponible.');
        $key = $this->registrationKey($email);
        abort_unless(Cache::add($key.':cooldown', true, 60), 429, 'Attendez une minute avant de demander un autre code.');
        $code = (string) random_int(100000, 999999);
        try {
            Cache::put($key, ['hash'=>Hash::make($code), 'remaining'=>5, 'expires'=>now()->addMinutes(10)->getTimestamp()], 600);
            Mail::raw("Votre code Motoka est $code. Il expire dans 10 minutes. Ne le communiquez à personne. Si vous n’avez pas demandé ce code, ignorez ce message.",
                fn ($message) => $message->to($email)->subject('Création de votre agence Motoka'));
        } catch (\Throwable $failure) {
            Cache::forget($key);
            Cache::forget($key.':cooldown');
            logger()->error('Échec de livraison du code de création Motoka.', ['type'=>get_class($failure)]);
            return response()->json(['message'=>'Impossible d’envoyer le code.'], 503);
        }
        return ['plan'=>$plan->only(['nomAgence','prix_mensuel','prix_annuel','devise','max_succursales','max_vehicules','max_utilisateurs'])];
    }

    public function registerFull(Request $request)
    {
        foreach (['admin_email','agence_email'] as $field) {
            if (is_string($request->input($field))) {
                $request->merge([$field=>Str::lower(trim($request->input($field)))]);
            }
        }
        $data = $request->validate([
            'agence_nom'=>'required|string|max:50', 'agence_slug'=>'nullable|string|max:50|alpha_dash',
            'agence_email'=>'required|string|email|max:50', 'agence_telephone'=>'required|string|max:20',
            'agence_adresse'=>'nullable|string|max:50', 'admin_name'=>'required|string|max:255',
            'admin_email'=>'required|string|email|max:255', 'admin_password'=>'required|string|min:8|max:72',
            'admin_telephone'=>'required|string|max:20', 'code'=>'required|digits:6',
        ]);
        $key = $this->registrationKey($data['admin_email']);
        return Cache::lock($key.':lock', 15)->block(3, function () use ($key, $data) {
            $challenge = Cache::get($key);
            $expires = $challenge['expires'] ?? null;
            if (!is_int($expires) || $expires <= now()->getTimestamp()) {
                Cache::forget($key);
                throw ValidationException::withMessages(['code'=>'Code expiré ou indisponible. Demandez un nouveau code.']);
            }
            if (!Hash::check((string) $data['code'], $challenge['hash'])) {
                if (--$challenge['remaining'] > 0) {
                    Cache::put($key, $challenge, now()->setTimestamp($expires));
                } else {
                    Cache::forget($key);
                }
                throw ValidationException::withMessages(['code'=>'Code incorrect ou expiré. Demandez un nouveau code après cinq essais.']);
            }
            Validator::make($data, [
                'agence_email'=>'unique:agences,email', 'admin_email'=>'unique:users,email',
                'agence_slug'=>'nullable|unique:agences,slug',
            ], [
                'agence_email.unique'=>'Cette adresse est déjà utilisée par une agence.',
                'admin_email.unique'=>'Un compte existe déjà avec cette adresse. Connectez-vous.',
            ])->validate();
            $result = DB::transaction(function () use ($data) {
                $plan = Abonnement::where('slug', 'starter')->first();
                abort_unless($plan, 503, 'Offre Starter indisponible.');
                $base = $data['agence_slug'] ?? (Str::slug($data['agence_nom']) ?: 'agence');
                $base = Str::limit($base, 50, '');
                $slug = $base;
                for ($n = 1; Agence::where('slug', $slug)->exists(); $n++) {
                    $slug = Str::limit($base, 40, '').'-'.$n;
                }
                $agence = Agence::create([
                    'nom'=>$data['agence_nom'], 'slug'=>$slug, 'email'=>$data['agence_email'],
                    'telephone'=>$data['agence_telephone'], 'adresse'=>$data['agence_adresse'] ?? null,
                    'plan_enum'=>'starter', 'IdAbonnement'=>$plan->getKey(), 'statut_enum'=>'actif',
                ]);
                $admin = User::create([
                    'name'=>$data['admin_name'], 'email'=>$data['admin_email'], 'password'=>Hash::make($data['admin_password']),
                    'telephone'=>$data['admin_telephone'], 'role_enum'=>'adminAgence',
                    'Idagence'=>$agence->getKey(), 'est_actif'=>true,
                ]);
                $admin->forceFill(['email_verified_at'=>now()])->save();
                return response()->json([
                    'message'=>'Agence et administrateur créés avec succès', 'agence'=>$agence, 'admin'=>$admin,
                    'token'=>$admin->createToken('auth_token')->plainTextToken,
                ], 201);
            });
            Cache::forget($key);
            return $result;
        });
    }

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
