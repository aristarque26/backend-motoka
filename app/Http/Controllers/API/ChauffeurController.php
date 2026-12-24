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

    private function performanceScope(Request $request, User $account)
    {
        $actor = $request->user();
        abort_unless($account->Idagence && $account->chauffeur &&
            $account->chauffeur->Idagence == $account->Idagence, 404);
        $query = DB::table('courses as c')->where('c.Idagence', $account->Idagence)
            ->where('c.statut_enum', 'termine');
        if ($actor->role_enum === 'adminSuccursale') {
            $branch = $actor->Idsuccursale;
            abort_unless($branch, 403);
            $query->where(fn ($q) => $q->where('c.Idsuccursale', $branch)->orWhere('c.Idsuccursale_arrivee', $branch));
        }
        return $query;
    }

    public function evaluate(Request $request, int $id, int $course)
    {
        return DB::transaction(function () use ($request, $id, $course) {
            $account = $this->account($request, $id, true);
            $data = $request->validate(['note'=>'required|integer|between:1,5','commentaire'=>'nullable|string|max:500']);
            $driver = $account->chauffeur;
            $trip = $this->performanceScope($request, $account)->where('c.Idchauffeur', $driver->Idchauffeur)
                ->where('c.Idcource', $course)->lockForUpdate()->first();
            abort_unless($trip, 404, 'Course terminée introuvable pour ce chauffeur.');
            abort_if(DB::table('driver_reviews')->where('course_id', $course)->exists(), 409, 'Course déjà évaluée.');
            DB::table('driver_reviews')->insert($data + [
                'course_id'=>$course, 'author_id'=>$request->user()->id, 'created_at'=>now(),
            ]);
            $average = DB::table('driver_reviews as r')->join('courses as c','c.Idcource','=','r.course_id')
                ->where('c.Idchauffeur',$driver->Idchauffeur)->where('c.Idagence',$account->Idagence)->avg('r.note');
            $driver->update(['NoteMoyenne'=>round($average, 2)]);
            return response()->json(['note'=>(int)$data['note']], 201);
        });
    }

    public function performance(Request $request, int $id)
    {
        $account = $this->account($request, $id);
        $request->validate(['page'=>'integer|min:1','filtre'=>'in:toutes,attente,notees']);
        $scope = $this->performanceScope($request, $account)
            ->leftJoin('driver_reviews as r','r.course_id','=','c.Idcource');
        $mine = (clone $scope)->where('c.Idchauffeur',$account->chauffeur->Idchauffeur);
        $deadline = match (DB::getDriverName()) {
            'sqlite' => "datetime(c.departureTime, '+15 minutes')",
            'pgsql' => "c.departureTime + interval '15 minutes'",
            default => 'DATE_ADD(c.departureTime, INTERVAL 15 MINUTE)',
        };
        $actual = 'COALESCE(c.depart_signale_le,c.depart_confirme_le)';
        $stats = (clone $mine)->selectRaw("COUNT(*) AS total, COUNT(r.note) AS notes, ROUND(AVG(r.note),2) AS moyenne,
            COUNT(CASE WHEN c.departureTime IS NOT NULL THEN $actual END) AS mesures,
            COUNT(CASE WHEN $actual <= $deadline THEN 1 END) AS ponctuels")->first();

        // Four consecutive seven-day periods, including today in Lubumbashi.
        $end = now('Africa/Lubumbashi')->addDay()->startOfDay()->utc();
        $weeks = [];
        for ($i = 0; $i < 4; $i++) {
            $start = $end->copy()->subDays(7);
            $weeks[] = (clone $mine)->where('c.arrivee_confirme_le','>=',$start)
                ->where('c.arrivee_confirme_le','<',$end)->count();
            $end = $start;
        }
        $branch = $request->user()->role_enum === 'adminSuccursale';
        $ranking = $scope->join('chauffeurs as d','d.Idchauffeur','=','c.Idchauffeur')
            ->join('users as u','u.id','=','d.Idutilisateur')
            ->where('u.Idagence',$account->Idagence)->where('d.Idagence',$account->Idagence)
            ->where('u.role_enum','chauffeur')->where('u.est_actif',true)
            ->when($branch, fn ($q) => $q->where('u.Idsuccursale',$account->Idsuccursale))
            ->whereNotNull('r.note')->groupBy('u.id','u.name')
            ->selectRaw('u.id, u.name, ROUND(AVG(r.note),2) AS moyenne, COUNT(*) AS notes')
            ->orderByDesc('moyenne')->orderByDesc('notes')->orderBy('u.id')->limit(10)->get();

        $history = $mine->when($request->filtre === 'attente', fn ($q) => $q->whereNull('r.note'))
            ->when($request->filtre === 'notees', fn ($q) => $q->whereNotNull('r.note'))
            ->orderByDesc('c.arrivee_confirme_le')->orderByDesc('c.Idcource')
            ->paginate(5,['c.Idcource','c.nomCourse','c.AdresseDepart','c.AdresseArrive','c.arrivee_confirme_le',
                'r.note','r.commentaire','r.created_at as evalue_le'])
            ->through(function ($row) {
                foreach (['arrivee_confirme_le','evalue_le'] as $field) {
                    if ($row->$field) $row->$field = \Illuminate\Support\Carbon::parse($row->$field)->toISOString();
                }
                return $row;
            });
        return ['stats'=>$stats,'semaines'=>array_reverse($weeks),'classement'=>$ranking,
            'perimetre'=>$branch ? 'succursale' : 'agence','historique'=>$history];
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
