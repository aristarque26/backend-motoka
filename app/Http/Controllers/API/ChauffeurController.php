<?php

namespace App\Http\Controllers\API;

use App\Services\RecordHistory;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Chauffeur;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Validator;

class ChauffeurController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth:sanctum');
    }

    /**
     * Vérifier le droit de gestion des chauffeurs
     */
    private function canManageDrivers($user)
    {
        return in_array($user->role_enum, ['adminAgence', 'superAdmin', 'adminSuccursale']);
    }

    /**
     * Vérifier si l'utilisateur connecté est chauffeur
     */
    private function isChauffeur($user)
    {
        return $user->role_enum === 'chauffeur';
    }

    // =============================================
    public function available(Request $request)
    {
        $user = $request->user();
        abort_unless(in_array($user->role_enum, ['superAdmin', 'adminAgence', 'dispatcher', 'adminSuccursale']), 403);
        $agency = $user->role_enum === 'superAdmin' ? $request->integer('Idagence') : $user->Idagence;
        abort_unless($agency, 422, 'Agence obligatoire.');
        $branch = $user->role_enum === 'superAdmin' ? null : $user->Idsuccursale;
        abort_if($user->role_enum === 'adminSuccursale' && !$branch, 403);
        $branch = $branch ?: $request->integer('Idsuccursale');

        return Chauffeur::available()->where('Idagence', $agency)
            ->when($branch, fn ($query) => $query->whereHas('utilisateur', fn ($u) =>
                $u->where(fn ($scope) => $scope->whereNull('Idsuccursale')->orWhere('Idsuccursale', $branch))))
            ->orderBy('Idchauffeur')->paginate(50, ['Idchauffeur', 'nomChauffeur', 'telephone']);
    }

    // PARTIE ADMIN (création du compte chauffeur)
    // =============================================

    /**
     * Lister tous les chauffeurs (admin uniquement)
     */
    public function index(Request $request)
    {
        try {
            $user = $request->user();

            if (!$this->canManageDrivers($user)) {
                return response()->json([
                    'message' => 'Accès non autorisé'
                ], 403);
            }

            $query = User::where('role_enum', 'chauffeur')
                ->with(['chauffeur', 'agence:Idagence,nom', 'succursale:Idsuccursale,nom']);

            // Filtre par agence pour un admin normal
            if ($user->role_enum !== 'superAdmin') {
                $query->where('Idagence', $user->Idagence);
            }

            if ($user->role_enum === 'adminSuccursale') {
                $query->where('Idsuccursale', $user->Idsuccursale);
            }
            // Filtre par statut
            if ($request->filled('q')) {
                $like = '%'.$request->string('q').'%';
                $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('prenom', 'like', $like)
                    ->orWhere('telephone', 'like', $like)->orWhere('email', 'like', $like)
                    ->orWhereHas('chauffeur', fn ($p) => $p->where('numeroPermis', 'like', $like)->orWhere('nomChauffeur', 'like', $like)));
            }
            if ($request->filled('Idagence')) {
                $query->where('Idagence', $request->integer('Idagence'));
            }
            if ($request->statut === 'incomplet') {
                $query->doesntHave('chauffeur');
            } elseif ($request->statut === 'dispo') {
                $query->where('est_actif', true)->whereHas('chauffeur', fn ($p) => $p->available());
            } elseif ($request->filled('statut')) {
                $query->whereHas('chauffeur', function ($q) use ($request) {
                    $q->where('statut_Enum', $request->statut);
                });
            }

            $chauffeurs = $query->latest('id')->paginate(20);

            return response()->json([
                'success' => true,
                'data' => $chauffeurs
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile()
            ], 500);
        }
    }

    /**
     * Créer un compte chauffeur (admin uniquement)
     * Crée uniquement l'utilisateur, pas encore la fiche chauffeur
     */
    public function store(Request $request)
    {
        try {
            $user = $request->user();

            if (!$this->canManageDrivers($user)) {
                return response()->json(['message' => 'Accès non autorisé'], 403);
            }

            // Déterminer l'agence
            $agenceId = $user->role_enum === 'superAdmin'
                ? $request->Idagence
                : $user->Idagence;

            if ($user->role_enum === 'superAdmin' && !$request->Idagence) {
                return response()->json(['message' => 'Idagence requis pour super_admin'], 422);
            }

            $validator = Validator::make($request->all(), [
                'name' => 'required|string|max:255',
                'prenom' => 'nullable|string|max:100',
                'Idsuccursale' => ['nullable', 'integer', Rule::exists('succursales', 'Idsuccursale')->where('Idagence', $agenceId)],
                'email' => 'required|email|unique:users,email',
                'password' => 'required|min:6|confirmed',
                'telephone' => 'required|string|max:20',
            ]);

            if ($validator->fails()) {
                return response()->json(['errors' => $validator->errors()], 422);
            }

            // Création du compte utilisateur (authentification)
            $newUser = User::create([
                'name' => $request->name,
                'prenom' => $request->prenom ?? '',
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'telephone' => $request->telephone,
                'role_enum' => 'chauffeur',
                'photo' => 'default-avatar.png',
                'Idagence' => $agenceId,
                'Idsuccursale' => $user->Idsuccursale ?? $request->Idsuccursale,
                'est_actif' => true,
            ]);

            return response()->json([
                'message' => 'Compte chauffeur créé avec succès. Le chauffeur doit maintenant compléter son profil.',
                'user' => $newUser,
                'email' => $newUser->email,

            ], 201);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile()
            ], 500);
        }
    }

    private function account(Request $request, int $id, bool $lock = false): User
    {
        $actor = $request->user();
        abort_unless($this->canManageDrivers($actor), 403);
        return User::where('role_enum', 'chauffeur')
            ->when($actor->role_enum === 'adminSuccursale', fn ($q) => $q->where('Idsuccursale', $actor->Idsuccursale))
            ->when($actor->role_enum !== 'superAdmin', fn ($q) => $q->where('Idagence', $actor->Idagence))
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->findOrFail($id);
    }

    public function show(Request $request, int $id)
    {
        $account = $this->account($request, $id)->load(['chauffeur', 'agence:Idagence,nom', 'succursale:Idsuccursale,nom']);
        $account->chauffeur?->refreshCourseTotals();
        return $account;
    }

    public function courses(Request $request, int $id)
    {
        $account = $this->account($request, $id);
        if ($request->has('taille')) {
            $query = \Illuminate\Support\Facades\DB::table('courses')->where('Idagence', $account->Idagence)
                ->where('Idchauffeur', $account->chauffeur?->getKey() ?? 0);
            if ($request->user()->role_enum === 'adminSuccursale') {
                $branch = $request->user()->Idsuccursale ?: 0;
                $query->where(fn ($q) => $q->where('Idsuccursale', $branch)->orWhere('Idsuccursale_arrivee', $branch));
            }
            return RecordHistory::courses($request, $query);
        }
        return ['data' => $account->chauffeur?->courses()->where('Idagence', $account->Idagence)
            ->latest('Idcource')->get() ?? []];
    }


    private function writeProfile(Request $request, User $account, bool $admin): Chauffeur
    {
        $profile = $account->chauffeur;
        $required = $profile ? 'sometimes|required' : 'required';
        $rules = [
            'numeroPermis' => [...explode('|', $required), 'string', 'regex:/^[A-Z0-9]{5,20}$/',
                Rule::unique('chauffeurs', 'numeroPermis')->ignore($profile)],
            'DateValidite' => "$required|date_format:Y-m-d|after:today",
            'telephone' => 'sometimes|required|string|max:20',
            'adresse' => 'nullable|string|max:50',
            'photo' => 'nullable|string|max:50',
            'Url_Permis' => 'nullable|string|max:50',
        ];
        if ($admin) {
            $rules += [
                'nomChauffeur' => 'sometimes|required|string|max:50',
                'statut_Enum' => 'sometimes|required|in:dispo,en_course,conge,suspendu',
                'type_contrat' => 'sometimes|required|in:salarie,adherent',
                'salaireBase' => 'sometimes|required|numeric|min:0',
                'commission' => 'sometimes|required|numeric|between:0,100',
                'frais_adhesion' => 'sometimes|required|numeric|min:0',
                'mode_paiement' => 'sometimes|in:especes,carte_bancaire,m_pesa,orange_money,airtel_money',
            ];
        }
        $data = $request->validate($rules, [
            'numeroPermis.required' => 'Le numéro du permis est obligatoire.',
            'numeroPermis.regex' => 'Utilisez 5 à 20 lettres majuscules ou chiffres.',
            'numeroPermis.unique' => 'Ce permis est déjà enregistré.',
            'DateValidite.required' => 'La date de validité du permis est obligatoire.',
            'DateValidite.after' => 'La date du permis doit être postérieure à aujourd’hui.',
        ]);
        abort_unless($account->Idagence, 422, 'Aucune agence affectée.');
        if ($profile && $profile->Idagence !== $account->Idagence) {
            abort(409, 'La fiche et le compte ne sont pas dans la même agence.');
        }
        if (!$profile) {
            $profile = new Chauffeur([
                'Idutilisateur' => $account->id, 'Idagence' => $account->Idagence,
                'nomChauffeur' => mb_substr($account->name, 0, 50), 'telephone' => $account->telephone,
                'DateEmbauche' => today(), 'statut_Enum' => 'dispo', 'type_contrat' => 'salarie',
                'salaireBase' => 0, 'commission' => 0, 'revenu' => 0, 'NbreCourse' => 0, 'NoteMoyenne' => 0,
            ]);
        }
        $oldContract = $profile->type_contrat;
        if (isset($data['statut_Enum']) && $data['statut_Enum'] !== $profile->statut_Enum) {
            abort_if($data['statut_Enum'] === 'en_course' ||
                ($profile->exists && $profile->courses()->where('statut_enum', 'en_cours')->exists()),
                409, 'Le statut en course dépend de la course en cours.');
        }
        $profile->fill(collect($data)->except(['frais_adhesion', 'mode_paiement'])->all());
        abort_unless($profile->telephone, 422, 'Téléphone obligatoire.');
        if (($data['statut_Enum'] ?? null) === 'dispo' && $profile->DateValidite->lt(today())) {
            abort(422, 'Renouvelez le permis avant de rendre ce chauffeur disponible.');
        }
        $profile->save();
        if (isset($data['telephone'])) {
            $account->update(['telephone' => $data['telephone']]);
        }
        if ($profile->type_contrat === 'adherent' && $oldContract !== 'adherent') {
            \App\Models\TransactionFinance::create([
                'montant' => $data['frais_adhesion'] ?? 50, 'devise' => 'USD',
                'mode_paiement_Enum' => $data['mode_paiement'] ?? 'especes',
                'Type_Transaction_Enum' => 'autre', 'description' => 'Frais d’adhésion chauffeur partenaire',
                'Date_Paiement' => now(), 'Idagence' => $account->Idagence, 'Idchauffeur' => $profile->getKey(),
                'Idsuccursale' => $account->Idsuccursale,
            ]);
        }

        return $profile;
    }

    public function updateByAdmin(Request $request, int $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $account = $this->account($request, $id, true);
            $identity = $request->validate(['name' => 'sometimes|required|string|max:255', 'prenom' => 'sometimes|string|max:100']);
            $account->update($identity);
            $this->writeProfile($request, $account, true);
            return ['message' => 'Chauffeur mis à jour', 'user' => $account->fresh('chauffeur')];
        });
    }

    public function destroy(Request $request, int $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $account = $this->account($request, $id, true);
            $profile = $account->chauffeur()->lockForUpdate()->first();
            if ($profile) {
                foreach (['courses', 'salaire_chauffeurs', 'vehicules', 'transactions_finances'] as $table) {
                    abort_if(DB::table($table)->where('Idchauffeur', $profile->getKey())->exists(), 409,
                        'Ce chauffeur possède un historique. Désactivez son compte pour le conserver.');
                }
            }
            foreach (['clients', 'tickets_supps', 'recoit'] as $table) {
                abort_if(DB::table($table)->where('Idutilisateur', $id)->exists(), 409, 'Ce compte possède des données liées.');
            }
            $profile?->delete();
            $account->tokens()->delete();
            $account->delete();

            return ['message' => 'Chauffeur supprimé'];
        });
    }

    public function getMyProfile(Request $request)
    {
        $user = $request->user();
        abort_unless($this->isChauffeur($user), 403);
        $user->load('chauffeur');
        return ['user' => $user, 'chauffeur' => $user->chauffeur];
    }

    public function completeProfile(Request $request)
    {
        abort_unless($this->isChauffeur($request->user()), 403);
        return DB::transaction(function () use ($request) {
            $account = User::lockForUpdate()->findOrFail($request->user()->id);
            $profile = $this->writeProfile($request, $account, false);
            return response()->json(['message' => 'Profil enregistré', 'chauffeur' => $profile],
                $profile->wasRecentlyCreated ? 201 : 200);
        });
    }

    public function updateMyProfile(Request $request)
    {
        abort_unless($this->isChauffeur($request->user()), 403);
        abort_unless($request->user()->chauffeur()->exists(), 422, 'Complétez d’abord votre profil.');
        return $this->completeProfile($request);
    }
}
