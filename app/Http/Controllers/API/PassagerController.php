<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Passager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PassagerController extends Controller
{
    private function courses(Request $request)
    {
        $actor = $request->user();
        abort_unless(in_array($actor->role_enum, ['superAdmin', 'adminAgence', 'adminSuccursale', 'dispatcher']), 403);
        $query = Course::query();
        if ($actor->role_enum !== 'superAdmin') {
            abort_unless($actor->Idagence, 403);
            abort_if($actor->role_enum === 'adminSuccursale' && !$actor->Idsuccursale, 403);
            $query->where('Idagence', $actor->Idagence);
            if ($actor->Idsuccursale) {
                $query->where('Idsuccursale', $actor->Idsuccursale);
            }
        }
        return $query;
    }

    private function visible(Request $request)
    {
        return Passager::whereIn('Idcource', $this->courses($request)->select('Idcource'));
    }

    public function index(Request $request)
    {
        $query = $this->visible($request)->with('course', 'colis')->latest('Idpassager');
        if ($request->filled('Idcource')) {
            $query->where('Idcource', $request->integer('Idcource'));
        }
        return ['success' => true, 'data' => $request->has('page') ? $query->paginate(20) : $query->get()];
    }

    public function show(Request $request, $id)
    {
        return ['success' => true, 'data' => $this->visible($request)->with('course', 'colis')->findOrFail($id)];
    }

    private function open(Course $course): void
    {
        abort_if($course->type_course === 'colis', 422, 'Cette course transporte uniquement des colis.');
        abort_unless($course->statut_enum === 'en_attente', 409, 'Les réservations sont closes.');
    }

    private function seats(Course $course, int $count, ?int $except = null): void
    {
        $limit = $course->seatLimit();
        abort_unless($limit, 422, 'Affectez un véhicule ou précisez la capacité de la course.');
        $occupied = $course->passagers()->whereNull('annule_le')
            ->when($except, fn ($q) => $q->where('Idpassager', '!=', $except))->sum('nombre_sieges');
        abort_if($occupied + $count > $limit, 409, 'Places restantes insuffisantes.');
    }

    private function fields(Request $request, bool $create): array
    {
        $rule = $create ? 'required' : 'sometimes|required';
        return $request->validate([
            'nomPassager' => "$rule|string|max:255",
            'telephone' => 'nullable|string|max:20',
            'nombre_sieges' => "$rule|integer|min:1|max:10000",
            'tarif_unitaire' => 'sometimes|required|numeric|decimal:0,2|min:0|max:999999999.99',
        ]);
    }

    public function store(Request $request)
    {
        $courses = $this->courses($request);
        $input = $request->validate([
            'Idcource' => 'required|integer', 'reference' => 'nullable|string|max:64',
            'tarif_paye' => 'required_without:tarif_unitaire|numeric|decimal:0,2|min:0|max:9999999999999.99',
            'devise' => 'sometimes|in:CDF,USD', 'colis' => 'nullable|array',
            'colis.*.Description' => 'required|string|max:50', 'colis.*.Poids' => 'required|numeric|gt:0',
            'colis.*.prix' => 'required|numeric|min:0|decimal:0,2',
        ]);
        $data = $this->fields($request, true);
        $booking = isset($data['tarif_unitaire']);
        abort_if($booking && (isset($input['tarif_paye']) || !empty($input['colis']) ||
            ($input['devise'] ?? 'CDF') !== 'CDF'), 422, 'Réservez en CDF sans encaissement ni colis.');
        abort_if(!$booking && !empty($input['colis']) && empty($data['telephone']), 422, 'Téléphone requis pour les colis.');

        return DB::transaction(function () use ($courses, $input, $data, $booking) {
            $course = $courses->lockForUpdate()->findOrFail($input['Idcource']);
            if (isset($input['reference'])) {
                $existing = $course->passagers()->where('reference', $input['reference'])->first();
                if ($existing) {
                    abort_if((clone $existing)->fill($data)->isDirty() || $existing->annule_le ||
                        ($existing->tarif_unitaire !== null) !== $booking, 409, 'Référence déjà utilisée.');
                    return response()->json(['success' => true, 'data' => $existing->load('colis')]);
                }
            }
            $this->open($course);
            $otherMode = $course->passagers()->whereNull('annule_le');
            abort_if(($booking ? $otherMode->whereNull('tarif_unitaire') : $otherMode->whereNotNull('tarif_unitaire'))->exists(),
                409, 'Impossible de mélanger des paiements directs et des réservations sur la même course.');
            $this->seats($course, $data['nombre_sieges']);
            $passenger = $course->passagers()->create($data + [
                'reference' => $input['reference'] ?? null, 'Idagence' => $course->Idagence,
                'tarif_paye' => $input['tarif_paye'] ?? 0, 'devise' => $input['devise'] ?? 'CDF',
            ]);
            if (!$booking) {
                $this->legacyPayment($course, $passenger, $input['colis'] ?? []);
            }
            return response()->json(['success' => true, 'data' => $passenger->load('colis')], 201);
        });
    }

    private function legacyPayment(Course $course, Passager $passenger, array $parcels): void
    {
        $record = function ($amount, $type) use ($course, $passenger) {
            if ($amount > 0 && $course->chauffeur->type_contrat === 'salarie') {
                $course->transactions()->create([
                    'montant' => $amount, 'devise' => $passenger->devise, 'mode_paiement_Enum' => 'especes',
                    'Type_Transaction_Enum' => $type, 'description' => 'Paiement passager '.$passenger->Idpassager,
                    'Date_Paiement' => now(), 'Idagence' => $course->Idagence, 'Idsuccursale' => $course->Idsuccursale,
                ]);
            }
        };
        $record($passenger->tarif_paye, 'course');
        foreach ($parcels as $item) {
            $parcel = $passenger->colis()->create([
                'nomExpediteur' => $passenger->nomPassager, 'TelephoneExpedit' => $passenger->telephone,
                'nomDestinateur' => $passenger->nomPassager, 'CodeColis' => 'PKG-'.strtoupper(bin2hex(random_bytes(6))),
                'statut_enum' => 'enregistre', 'Description' => $item['Description'], 'Poids' => $item['Poids'],
                'prix' => $item['prix'], 'devise' => $passenger->devise, 'Idagence' => $course->Idagence,
                'Idsuccursale' => $course->Idsuccursale, 'Idclient' => $course->Idclient,
            ]);
            $course->attachParcels([$parcel->getKey()]);
            $record($item['prix'], 'colis');
        }
    }

    private function change(Request $request, $id, string $action)
    {
        $passenger = $this->visible($request)->findOrFail($id);
        return DB::transaction(function () use ($request, $passenger, $action) {
            $course = $this->courses($request)->lockForUpdate()->findOrFail($passenger->Idcource);
            $row = $course->passagers()->lockForUpdate()->findOrFail($passenger->getKey());
            $this->open($course);
            abort_if($row->annule_le, 409, 'Réservation annulée.');
            if ($action === 'issue') {
                $this->seats($course, $row->nombre_sieges, $row->getKey());
                $row->billet ??= 'MTK-'.strtoupper(bin2hex(random_bytes(8)));
            } else {
                abort_if($row->tarif_unitaire === null || $row->colis()->exists(), 409, 'Dossier avec paiement ou colis lié.');
                if ($action === 'cancel') {
                    $row->annule_le = now();
                } else {
                    abort_if($row->billet, 409, 'Billet déjà émis.');
                    $fields = $this->fields($request, false);
                    $this->seats($course, $fields['nombre_sieges'] ?? $row->nombre_sieges, $row->getKey());
                    $row->fill($fields);
                }
            }
            $row->save();
            return ['success' => true, 'data' => $row];
        });
    }

    public function update(Request $request, $id)
    {
        return $this->change($request, $id, 'edit');
    }

    public function issue(Request $request, $id)
    {
        return $this->change($request, $id, 'issue');
    }

    public function destroy(Request $request, $id)
    {
        return $this->change($request, $id, 'cancel');
    }
}
