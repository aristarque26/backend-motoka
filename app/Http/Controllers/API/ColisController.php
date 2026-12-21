<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Colis;
use App\Services\Inbox;
use App\Models\Course;
use App\Models\Succursale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ColisController extends Controller
{
    private function scope(Request $request)
    {
        $actor = $request->user();
        abort_unless(in_array($actor->role_enum, ['superAdmin', 'adminAgence', 'dispatcher', 'adminSuccursale']), 403);
        $query = Colis::query();
        if ($actor->role_enum !== 'superAdmin') {
            abort_unless($actor->Idagence, 403);
            abort_if($actor->role_enum === 'adminSuccursale' && !$actor->Idsuccursale, 403);
            $query->where('Idagence', $actor->Idagence);
            if ($actor->Idsuccursale) {
                $query->where(fn ($q) => $q->where('Idsuccursale', $actor->Idsuccursale)
                    ->orWhere('Idsuccursale_reception', $actor->Idsuccursale));
            }
        }
        return $query;
    }

    public function index(Request $request)
    {
        $query = $this->scope($request);
        $request->validate(['statut' => 'sometimes|in:enregistre,en_transit,recu,livre,recupere',
            'code' => 'nullable|string|max:50', 'page' => 'sometimes|integer|min:1']);
        foreach (['Idagence', 'Idsuccursale'] as $key) {
            if ($request->filled($key)) {
                $column = $key === 'Idsuccursale' && $request->statut === 'recu' ? 'Idsuccursale_reception' : $key;
                $query->where($column, $request->integer($key));
            }
        }
        if ($request->statut === 'recu') {
            $query->whereNotNull('recu_le')->whereIn('statut_enum', ['en_transit', 'livre']);
            if ($request->user()->Idsuccursale && $request->user()->role_enum !== 'superAdmin') {
                $query->where('Idsuccursale_reception', $request->user()->Idsuccursale);
            }
        } elseif ($request->statut === 'en_transit') {
            $query->whereNull('recu_le')->where('statut_enum', 'en_transit');
        } elseif ($request->filled('statut')) {
            $query->where('statut_enum', $request->statut);
        }
        if ($request->filled('code')) {
            $like = '%'.$request->string('code').'%';
            $query->where(fn ($q) => $q->where('CodeColis', 'like', $like)
                ->orWhere('nomExpediteur', 'like', $like)->orWhere('nomDestinateur', 'like', $like));
        }
        if ($request->filled('pour_course')) {
            $course = Course::findOrFail($request->integer('pour_course'));
            $actor = $request->user();
            abort_if($actor->role_enum !== 'superAdmin' && ($actor->Idagence !== $course->Idagence ||
                ($actor->Idsuccursale && $actor->Idsuccursale !== $course->Idsuccursale)), 403);
            $query->where('Idagence', $course->Idagence)->where('Idsuccursale', $course->Idsuccursale);
        }
        if ($request->boolean('libre')) {
            $query->where('statut_enum', 'enregistre')->whereDoesntHave('courses', fn ($q) => $q->where('courses.statut_enum', '!=', 'annulee'));
        }
        return ['success' => true, 'data' => $query->with(['client', 'courses.origine:Idsuccursale,nom', 'courses.destination:Idsuccursale,nom', 'passager'])->latest('Idcolis')->paginate(20)];
    }

    public function show(Request $request, $id)
    {
        return ['success' => true, 'data' => $this->scope($request)->with(['client', 'courses.origine:Idsuccursale,nom', 'courses.destination:Idsuccursale,nom', 'passager'])->findOrFail($id)];
    }

    private function digest(Colis $parcel, string $code): string
    {
        return rtrim(base64_encode(hash_hmac('sha256', $parcel->CodeColis.'|'.$code, config('app.key'), true)), '=');
    }

    private function generate(Colis $parcel): string
    {
        $otp = (string) random_int(100000, 999999);
        $parcel->Otp_valide = $this->digest($parcel, $otp);
        $parcel->Otp_genere = now();
        $parcel->essais_otp = 0;
        $parcel->save();
        return $otp;
    }

    public function store(Request $request)
    {
        $this->scope($request);
        $user = $request->user();
        $root = $user->role_enum === 'superAdmin';
        $data = $request->validate([
            'reference' => 'nullable|string|max:64',
            'nomExpediteur' => 'required|string|max:50',
            'TelephoneExpedit' => 'required|string|max:50',
            'nomDestinateur' => 'required|string|max:50',
            'telephone_destinataire' => 'nullable|string|max:50',
            'Description' => 'nullable|string|max:50',
            'Poids' => 'required|numeric|decimal:0,2|min:0.1|max:999999',
            'methode_calcul_prix' => 'sometimes|in:poids,manuel',
            'tarif_kg' => 'required_if:methode_calcul_prix,poids|nullable|numeric|decimal:0,2|min:0|max:9999999',
            'prix' => 'required_unless:methode_calcul_prix,poids|numeric|decimal:0,2|min:0|max:9999999999999.99',
            'devise' => 'sometimes|in:CDF,USD',
            'Idclient' => 'nullable|integer', 'Idpassager' => 'nullable|integer',
            'Idagence' => ($root ? 'required' : 'sometimes').'|integer|exists:agences,Idagence',
            'Idsuccursale' => 'nullable|integer', 'Idcource' => 'required_with:Idpassager|nullable|integer',
            'statut_enum' => 'sometimes|in:enregistre',
        ]);
        $agency = $root ? $data['Idagence'] : $user->Idagence;
        $branch = (!$root && $user->Idsuccursale) ? $user->Idsuccursale : ($data['Idsuccursale'] ?? null);
        abort_if(isset($data['Idagence']) && $data['Idagence'] != $agency, 403);
        return DB::transaction(function () use ($user, $data, $agency, $branch) {
            $course = null;
            if (isset($data['Idcource'])) {
                $course = Course::where('Idagence', $agency)->when($branch, fn ($q) => $q->where('Idsuccursale', $branch))
                    ->lockForUpdate()->findOrFail($data['Idcource']);
                $branch = $course->Idsuccursale;
                abort_unless($course->statut_enum === 'en_attente', 409, 'Course déjà partie ou clôturée.');
                if (isset($data['Idpassager'])) {
                    abort_unless($course->passagers()->whereNull('annule_le')->whereKey($data['Idpassager'])->exists(),
                        422, 'Passager absent ou réservation annulée.');
                }
            }
            if ($branch) {
                abort_unless(Succursale::whereKey($branch)->where('Idagence', $agency)->exists(), 422, 'Succursale hors agence.');
            }
            if (isset($data['reference'])) {
                abort_if(Colis::where('reference', $data['reference'])->exists(), 409, 'Envoi déjà enregistré. Consultez la liste.');
            }
            if (isset($data['Idclient'])) {
                abort_unless(Client::whereKey($data['Idclient'])->where('Idagence', $agency)->exists(), 422, 'Client hors agence.');
            } else {
                $data['Idclient'] = Client::firstOrCreate([
                    'telephoneClient' => $data['TelephoneExpedit'], 'Idagence' => $agency, 'nomClient' => $data['nomExpediteur'],
                ], ['DateInscription' => now(), 'typeClient_ENUM' => 'particulier', 'Idutilisateur' => $user->id])->getKey();
            }
            if (($data['methode_calcul_prix'] ?? 'manuel') === 'poids') {
                $data['prix'] = round($data['Poids'] * $data['tarif_kg'], 2);
            } else {
                $data['tarif_kg'] = null;
            }
            unset($data['Idcource']);
            $data['Idagence'] = $agency;
            $data['Idsuccursale'] = $branch;
            $data['reference'] ??= bin2hex(random_bytes(16));
            $data['CodeColis'] = 'MOT-'.strtoupper(bin2hex(random_bytes(6)));
            $parcel = new Colis($data + ['statut_enum' => 'enregistre', 'devise' => 'CDF', 'methode_calcul_prix' => 'manuel']);
            $otp = $this->generate($parcel);
            if ($course) {
                $course->attachParcels([$parcel->getKey()]);
            }
            return response()->json(['success' => true, 'data' => $parcel, 'otp' => $otp], 201);
        });
    }

    private function checkPickup(Request $request, Colis $parcel): void
    {
        $actor = $request->user();
        if ($parcel->Idsuccursale_reception) {
            abort_unless($actor->role_enum === 'adminSuccursale' &&
                $actor->Idsuccursale === $parcel->Idsuccursale_reception, 403,
                'Seule la succursale de destination peut valider le retrait.');
        } else {
            abort_if($actor->role_enum === 'adminSuccursale', 409, 'Réception non confirmée.');
        }
    }

    public function renew(Request $request, $id)
    {
        abort_unless(in_array($request->user()->role_enum, ['adminAgence', 'superAdmin', 'adminSuccursale']), 403);
        return DB::transaction(function () use ($request, $id) {
            $parcel = $this->scope($request)->lockForUpdate()->findOrFail($id);
            if ($parcel->recu_le) {
                $this->checkPickup($request, $parcel);
            }
            abort_unless(in_array($parcel->statut_enum, ['enregistre', 'en_transit']), 409, 'Remise déjà effectuée.');
            return ['otp' => $this->generate($parcel)];
        });
    }

    public function update(Request $request, $id)
    {
        $data = $request->validate(['statut_enum' => 'required|in:livre,recupere', 'otp_saisi' => 'required_if:statut_enum,livre|digits_between:4,6']);
        return DB::transaction(function () use ($request, $id, $data) {
            $parcel = $this->scope($request)->lockForUpdate()->findOrFail($id);
            $this->checkPickup($request, $parcel);
            if ($data['statut_enum'] === 'livre') {
                abort_unless($parcel->statut_enum === 'en_transit' && $parcel->courses()->where('courses.statut_enum', 'termine')->exists(),
                    409, 'Terminez le trajet avant la remise.');
                abort_if(!$parcel->Otp_genere || !$parcel->Otp_valide || $parcel->Otp_genere->lt(now()->subDays(7)) ||
                    $parcel->essais_otp >= 5, 422, 'Demandez un nouveau code à un administrateur.');
                $code = (string) $data['otp_saisi'];
                $valid = preg_match('/^\d{4,6}$/', $parcel->Otp_valide)
                    ? hash_equals($parcel->Otp_valide, $code)
                    : hash_equals($parcel->Otp_valide, $this->digest($parcel, $code));
                if (!$valid) {
                    $parcel->increment('essais_otp');
                    return response()->json(['message' => 'Code de remise incorrect.'], 422);
                }
                $parcel->Otp_valide = null;
                $parcel->livre_le = now();
            } else {
                abort_unless($parcel->statut_enum === 'livre', 409, 'Validez le code de remise au préalable.');
                $parcel->recupere_le = now();
                $parcel->retire_par = $request->user()->id;
                Inbox::collected($parcel->Idagence, $parcel->Idsuccursale, $parcel->CodeColis, $parcel->getKey());
            }
            $parcel->statut_enum = $data['statut_enum'];
            $parcel->save();
            return ['success' => true, 'data' => $parcel];
        });
    }

    public function destroy(Request $request, $id)
    {
        abort_unless(in_array($request->user()->role_enum, ['adminAgence', 'superAdmin', 'adminSuccursale']), 403);
        return DB::transaction(function () use ($request, $id) {
            $parcel = $this->scope($request)->lockForUpdate()->findOrFail($id);
            abort_if($parcel->statut_enum !== 'enregistre' || $parcel->courses()->exists() || !$parcel->reference,
                409, 'Suppression impossible pour un envoi historique ou affecté.');
            $parcel->delete();
            return ['success' => true, 'message' => 'Colis supprimé'];
        });
    }
}
