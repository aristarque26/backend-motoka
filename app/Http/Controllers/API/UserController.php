<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Abonnement;
use App\Models\Agence;
use App\Models\Succursale;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function __construct()
    {
        $this->middleware('role:superAdmin,adminAgence,adminSuccursale')->except('changePassword');
    }

    private function accounts(Request $request): Builder
    {
        $actor = $request->user();
        $query = User::query();
        if ($actor->role_enum !== 'superAdmin') {
            abort_unless($actor->Idagence, 403);
            if ($actor->role_enum === 'adminSuccursale') {
                $query->where('Idsuccursale', $actor->Idsuccursale)->whereNotIn('role_enum', ['adminAgence', 'adminSuccursale']);
            }
            $query->where('Idagence', $actor->Idagence)->where('role_enum', '!=', 'superAdmin');
        }

        return $query;
    }

    private function editable(Request $request, int $id): User
    {
        $target = $this->accounts($request)->lockForUpdate()->findOrFail($id);
        abort_if($request->user()->is($target), 403, 'Utilisez votre profil pour gérer votre compte.');
        abort_if($target->role_enum === 'superAdmin' ||
            ($target->role_enum === 'adminAgence' && $request->user()->role_enum !== 'superAdmin'),
            403, 'Ce compte est protégé.');

        return $target;
    }

    public function index(Request $request)
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:100',
            'role_enum' => 'nullable|string|max:40',
            'Idagence' => 'nullable|integer|min:1',
            'Idsuccursale' => 'nullable|integer|min:1',
            'est_actif' => 'nullable|boolean',
        ]);
        $users = $this->accounts($request)->with(['agence:Idagence,nom', 'succursale:Idsuccursale,nom,Idmanager']);
        foreach (['role_enum', 'Idagence', 'Idsuccursale', 'est_actif'] as $key) {
            if (isset($filters[$key])) {
                $users->where($key, $filters[$key]);
            }
        }
        if (isset($filters['q'])) {
            $like = '%'.$filters['q'].'%';
            $users->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('prenom', 'like', $like)
                ->orWhere('telephone', 'like', $like)->orWhere('email', 'like', $like));
        }

        return $users->latest('id')->paginate(20)->withQueryString();
    }

    public function show(Request $request, int $id)
    {
        return $this->accounts($request)->with(['agence:Idagence,nom', 'succursale:Idsuccursale,nom,Idmanager'])->findOrFail($id);
    }

    public function storeAdminAgence(Request $request)
    {
        abort_unless($request->user()->role_enum === 'superAdmin', 403);

        return $this->createAccount($request, 'adminAgence');
    }

    public function storeDispatcher(Request $request)
    {
        $request->validate(['role_enum' => 'sometimes|in:dispatcher,comptable,chauffeur']);

        return $this->createAccount($request, $request->input('role_enum', 'dispatcher'));
    }

    public function storeAdminSuccursale(Request $request)
    {
        return $this->createAccount($request, 'adminSuccursale');
    }

    private function fields(Request $request, ?User $target = null): array
    {
        $required = $target ? 'sometimes|required' : 'required';
        $data = $request->validate([
            'name' => "$required|string|max:255",
            'prenom' => 'nullable|string|max:100',
            'email' => [...explode('|', $required), 'email', 'max:255', Rule::unique('users')->ignore($target)],
            'telephone' => "$required|string|max:20",
            'password' => "$required|string|min:6|confirmed",
            'Idagence' => 'sometimes|required|integer|exists:agences,Idagence',
            'Idsuccursale' => 'nullable|integer|min:1',
        ], [
            'email.unique' => 'Cette adresse e-mail est déjà utilisée.',
            'password.confirmed' => 'Les mots de passe ne correspondent pas.',
        ]);
        if (array_key_exists('prenom', $data) || !$target) {
            $data['prenom'] ??= '';
        }
        if (isset($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        }

        return $data;
    }

    private function assignment(Request $request, array $data, string $role, ?User $target = null): array
    {
        $actor = $request->user();
        $agency = (int) ($data['Idagence'] ?? $target?->Idagence ?? $actor->Idagence);
        abort_if($actor->role_enum !== 'superAdmin' && $agency !== $actor->Idagence, 403, 'Agence non autorisée.');
        abort_unless($agency, 422, 'Agence requise.');
        $branch = array_key_exists('Idsuccursale', $data) ? $data['Idsuccursale'] : $target?->Idsuccursale;
        if ($actor->role_enum === 'adminSuccursale') {
            abort_if($role === 'adminSuccursale' || ($branch && $branch != $actor->Idsuccursale), 403);
            $branch = $actor->Idsuccursale;
        }
        abort_if($role === 'adminSuccursale' && !$branch, 422, 'Sélectionnez une succursale.');
        abort_if($role === 'adminAgence' && $branch, 422, 'Un administrateur d’agence couvre toute son agence.');
        if ($branch) {
            abort_unless(Succursale::where('Idagence', $agency)->whereKey($branch)->exists(),
                422, 'La succursale doit appartenir à cette agence.');
        }
        if ($target && $agency !== $target->Idagence) {
            abort_if($this->hasHistory($target), 409, 'Ce compte possède des données dans son agence actuelle.');
            $destination = Agence::lockForUpdate()->findOrFail($agency);
            $plan = Abonnement::where('slug', $destination->plan_enum)->firstOrFail();
            abort_if($destination->users()->count() >= $plan->max_utilisateurs, 403, 'Quota de destination atteint.');
        }

        return ['Idagence' => $agency, 'Idsuccursale' => $branch, 'role_enum' => $role];
    }

    private function createAccount(Request $request, string $role)
    {
        $data = $this->fields($request);
        $user = DB::transaction(function () use ($request, $data, $role) {
            $user = User::create(array_merge($data, $this->assignment($request, $data, $role),
                ['photo' => 'default-avatar.png', 'est_actif' => true]));
            if ($role === 'adminSuccursale' && $request->boolean('responsable')) {
                $branch = Succursale::lockForUpdate()->findOrFail($user->Idsuccursale);
                abort_if($branch->Idmanager, 409, 'Cette succursale a déjà un responsable.');
                $branch->update(['Idmanager' => $user->id]);
            }
            return $user;
        });

        return response()->json(['message' => 'Compte créé', 'user' => $user], 201);
    }

    private function hasHistory(User $user): bool
    {
        foreach (['clients', 'chauffeurs', 'tickets_supps', 'recoit'] as $table) {
            if (DB::table($table)->where('Idutilisateur', $user->id)->exists()) {
                return true;
            }
        }

        return DB::table('historique_abonnements')->where('user_id', $user->id)->exists();
    }

    private function checkManager(User $target): void
    {
        abort_if(Succursale::where('Idmanager', $target->id)->exists(), 409,
            'Retirez d’abord ce responsable de la fiche de sa succursale.');
    }

    public function update(Request $request, int $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $target = $this->editable($request, $id);
            $role = $request->input('role_enum', $target->role_enum);
            if ($role !== $target->role_enum) {
                $roles = ['adminSuccursale', 'dispatcher'];
                abort_unless(in_array($role, $roles, true) && in_array($target->role_enum, $roles, true),
                    403, 'Changement de rôle non autorisé.');
            }
            $data = $this->fields($request, $target);
            $target->fill(array_merge($data, $this->assignment($request, $data, $role, $target)));
            if ($target->isDirty(['Idsuccursale', 'Idagence', 'role_enum'])) {
                $this->checkManager($target);
            }
            if ($target->isDirty(['password', 'role_enum', 'Idagence', 'Idsuccursale', 'email'])) {
                $target->tokens()->delete();
            }
            $target->save();

            return ['message' => 'Compte modifié', 'user' => $target];
        });
    }

    public function destroy(Request $request, int $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $target = $this->editable($request, $id);
            $this->checkManager($target);
            abort_if($this->hasHistory($target), 409, 'Ce compte possède un historique. Désactivez-le pour le conserver.');
            $target->tokens()->delete();
            $target->delete();

            return ['message' => 'Compte supprimé'];
        });
    }

    public function toggleStatus(Request $request, int $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $target = $this->editable($request, $id);
            $data = $request->validate(['est_actif' => 'sometimes|required|boolean']);
            $target->est_actif = $data['est_actif'] ?? !$target->est_actif;
            if (!$target->est_actif) {
                $this->checkManager($target);
                $target->tokens()->delete();
            }
            $target->save();

            return ['message' => 'Statut mis à jour', 'user' => $target];
        });
    }

    public function changePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => 'required|string',
            'new_password' => 'required|string|min:6|confirmed|different:current_password',
        ], [
            'new_password.confirmed' => 'Les mots de passe ne correspondent pas.',
            'new_password.different' => 'Choisissez un mot de passe différent.',
        ]);
        $user = $request->user();
        abort_unless(Hash::check($data['current_password'], $user->password), 422, 'Mot de passe actuel incorrect.');
        DB::transaction(function () use ($user, $data) {
            $user->update(['password' => Hash::make($data['new_password'])]);
            $current = $user->currentAccessToken();
            $user->tokens()->when($current instanceof \Laravel\Sanctum\PersonalAccessToken,
                fn ($query) => $query->whereKeyNot($current->getKey()))->delete();
        });

        return ['message' => 'Mot de passe modifié'];
    }
}
