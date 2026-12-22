<?php

namespace App\Http\Controllers\API;

use App\Services\RecordHistory;

use App\Http\Controllers\Controller;
use App\Models\Succursale;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SuccursaleController extends Controller
{
    public function __construct()
    {
        $this->middleware('role:superAdmin,adminAgence')->except(['index', 'show']);
        $this->middleware('role:superAdmin,adminAgence,adminSuccursale')->only(['index', 'show']);
    }

    private function scope(Request $request)
    {
        $user = $request->user();
        $query = Succursale::query();
        if ($user->role_enum !== 'superAdmin') {
            abort_unless($user->Idagence, 403);
            $query->where('Idagence', $user->Idagence);
            if ($user->role_enum === 'adminSuccursale') {
                $query->whereKey($user->Idsuccursale ?? 0);
            }
        }

        return $query;
    }

    public function index(Request $request)
    {
        $filters = $request->validate([
            'Idagence' => 'nullable|integer|min:1',
            'q' => 'nullable|string|max:100',
        ]);
        $query = $this->scope($request)->with(['agence:Idagence,nom', 'manager:id,name,Idagence']);
        if (isset($filters['Idagence'])) {
            $query->where('Idagence', $filters['Idagence']);
        }
        if (isset($filters['q'])) {
            $like = '%'.$filters['q'].'%';
            $query->where(fn ($q) => $q->where('nom', 'like', $like)
                ->orWhere('ville', 'like', $like)->orWhere('telephone', 'like', $like));
        }

        $page = $query->latest('Idsuccursale')->paginate(15)->withQueryString();
        foreach ($page as $branch) {
            $this->filterManager($branch);
        }

        return $page;
    }

    private function filterManager(Succursale $branch): void
    {
        if ($branch->manager && $branch->manager->Idagence !== $branch->Idagence) {
            $branch->setRelation('manager', null);
        }
    }

    private function dashboard(Request $request, Succursale $branch)
    {
        $request->validate(['rubrique'=>'in:apercu,courses,personnel,vehicules,colis,recettes,depenses',
            'sens'=>'nullable|in:depart,arrivee', 'groupe'=>'nullable|in:chauffeurs,equipe']);
        $base = fn ($table, $column = 'Idsuccursale') => DB::table($table)
            ->where('Idagence', $branch->Idagence)->where($column, $branch->getKey());
        $arrival = $request->sens === 'arrivee';
        $sent = $base('colis')->whereIn('statut_enum', ['en_transit','livre','recupere']);
        $received = $base('colis', 'Idsuccursale_reception')->whereNotNull('recu_le');
        $people = $base('users')->whereNotIn('role_enum', ['superAdmin','client']);
        switch ($request->rubrique) {
            case 'courses':
                return RecordHistory::courses($request, $base('courses', $arrival ? 'Idsuccursale_arrivee' : 'Idsuccursale'));
            case 'recettes':
                return RecordHistory::page($request, $base('transactions_finances')->whereNull('annule_le')
                    ->select('IdTransactionFinance as id','Date_Paiement as jour','Type_Transaction_Enum as categorie','montant','devise')
                    ->latest('Date_Paiement')->latest('IdTransactionFinance'));
            case 'depenses':
                return RecordHistory::page($request, $base('depenses')->whereNull('annule_le')
                    ->select('IdDepense as id','Date_Depense as jour','typeDepense_ENUM as categorie','Montant as montant','devise')
                    ->latest('Date_Depense')->latest('IdDepense'));
            case 'vehicules':
                return RecordHistory::page($request, $base('vehicules')->select('Idvehicule','immatriculation','statut_enum','marque')->latest('Idvehicule'));
            case 'personnel':
                if ($request->filled('groupe')) {
                    $people->where('role_enum', $request->groupe === 'chauffeurs' ? '=' : '!=', 'chauffeur');
                }
                return RecordHistory::page($request, $people->select('id','name','prenom','role_enum')->latest('id'));
            case 'colis':
                return RecordHistory::page($request, ($arrival ? $received : $sent)
                    ->select('Idcolis','CodeColis','statut_enum','recu_le')->latest('Idcolis'));
        }
        $branch->load('agence:Idagence,nom', 'manager:id,name,Idagence');
        $this->filterManager($branch);
        $branch->departs = $base('courses')->groupBy('statut_enum')
            ->selectRaw('statut_enum, count(*) as nombre')->pluck('nombre', 'statut_enum');
        $branch->arrivees = $base('courses','Idsuccursale_arrivee')->count();
        $branch->chauffeurs_count = (clone $people)->where('role_enum','chauffeur')->count();
        $branch->personnel_count = $people->count();
        $branch->vehicules_count = $base('vehicules')->count();
        $branch->expedies = $sent->count();
        $branch->recus = $received->count();
        $balances = [];
        foreach (['recettes'=>['transactions_finances','montant'], 'depenses'=>['depenses','Montant']] as $key => [$table,$amount]) {
            $rows = $base($table)->whereNull('annule_le')->groupBy('devise')
                ->selectRaw("devise, SUM(ROUND($amount * 100)) AS cents")->get();
            foreach ($rows as $row) {
                $currency = $row->devise ?: 'CDF';
                $balances[$currency][$key] = ($balances[$currency][$key] ?? 0) + $row->cents / 100;
            }
        }
        $branch->finances = $balances;
        return $branch;
    }

    public function show(Request $request, $id)
    {
        $branch = $this->scope($request)->findOrFail($id);
        if ($request->filled('rubrique')) {
            return $this->dashboard($request, $branch);
        }
        $branch->load([
            'agence:Idagence,nom', 'manager:id,name,Idagence',
            'users' => fn ($q) => $q->where('Idagence', $branch->Idagence)
                ->select('id', 'name', 'role_enum', 'Idsuccursale'),
            'vehicules' => fn ($q) => $q->where('Idagence', $branch->Idagence)
                ->select('Idvehicule', 'immatriculation', 'statut_enum', 'Idsuccursale'),
        ]);
        $this->filterManager($branch);
        $courses = DB::table('courses')->where('Idagence', $branch->Idagence)
            ->where('Idsuccursale', $branch->getKey());
        $branch->courses_count = $courses->count();
        $branch->courses = $courses->latest('Idcource')->limit(10)->get(['Idcource', 'nomCourse', 'statut_enum']);

        return $branch;
    }

    private function candidates(int $agency, ?int $branch)
    {
        return User::where('Idagence', $agency)->where('role_enum', 'adminSuccursale')
            ->where('est_actif', true)
            ->where(function ($q) use ($branch) {
                $q->whereNull('Idsuccursale');
                if ($branch) {
                    $q->orWhere('Idsuccursale', $branch);
                }
            })
            ->whereNotIn('id', Succursale::select('Idmanager')->whereNotNull('Idmanager')
                ->when($branch, fn ($q) => $q->where('Idsuccursale', '!=', $branch)));
    }

    public function managers(Request $request)
    {
        $data = $request->validate(['Idagence' => 'required|integer', 'Idsuccursale' => 'nullable|integer']);
        $agency = (int) $data['Idagence'];
        abort_unless($request->user()->role_enum === 'superAdmin' || $agency === $request->user()->Idagence, 403);
        if (isset($data['Idsuccursale'])) {
            $this->scope($request)->where('Idagence', $agency)->findOrFail($data['Idsuccursale']);
        }

        return $this->candidates($agency, $data['Idsuccursale'] ?? null)->orderBy('name')->get(['id', 'name', 'email']);
    }

    private function saveBranch(Request $request, $id = null)
    {
        $branch = $id ? $this->scope($request)->lockForUpdate()->findOrFail($id) : new Succursale();
        $required = $id ? 'sometimes|required' : 'required';
        $data = $request->validate([
            'nom' => "$required|string|max:100",
            'ville' => "$required|string|max:100",
            'adresse' => "$required|string|max:255",
            'telephone' => "$required|string|max:50",
            'Idmanager' => 'nullable|integer|min:1',
            'Idagence' => $id ? 'prohibited' : 'sometimes|required|integer|exists:agences,Idagence',
        ]);
        if (!$id) {
            $agency = $request->user()->role_enum === 'superAdmin' ? ($data['Idagence'] ?? null) : $request->user()->Idagence;
            abort_unless($agency, 422, 'Agence obligatoire.');
            abort_if(isset($data['Idagence']) && (int) $data['Idagence'] !== (int) $agency, 403);
            $branch->Idagence = (int) $agency;
        }
        unset($data['Idagence']);
        $manager = null;
        if (isset($data['Idmanager']) && (int) $data['Idmanager'] !== $branch->Idmanager) {
            $manager = $this->candidates($branch->Idagence, $branch->getKey())->lockForUpdate()->find($data['Idmanager']);
            if (!$manager) {
                throw ValidationException::withMessages(['Idmanager' => 'Ce responsable est indisponible pour cette succursale.']);
            }
        }
        $branch->fill($data)->save();
        // Retirer la responsabilité ne supprime pas le rattachement du personnel.
        if ($manager) {
            $manager->update(['Idsuccursale' => $branch->getKey()]);
        }

        return response()->json($branch, $id ? 200 : 201);
    }

    public function store(Request $request)
    {
        return DB::transaction(fn () => $this->saveBranch($request));
    }

    public function update(Request $request, $id)
    {
        return DB::transaction(fn () => $this->saveBranch($request, $id));
    }

    public function destroy(Request $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $branch = $this->scope($request)->lockForUpdate()->findOrFail($id);
            $linked = $branch->Idmanager || DB::table('courses')->where('Idsuccursale_arrivee', $id)->exists() || DB::table('itineraries')->where('Idsuccursale', $id)
                ->orWhere('Idsuccursale_depart', $id)->orWhere('Idsuccursale_arrivee', $id)->exists();
            foreach (['users', 'vehicules', 'courses', 'colis', 'depenses', 'transactions_finances'] as $table) {
                $linked = $linked || DB::table($table)->where('Idsuccursale', $id)->exists();
            }
            abort_if($linked, 409, 'Des données sont encore rattachées à cette succursale.');
            $branch->delete();

            return response()->noContent();
        });
    }
}
