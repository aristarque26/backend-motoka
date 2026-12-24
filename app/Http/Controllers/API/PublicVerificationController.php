<?php

namespace App\Http\Controllers\API;

use App\Models\Agence;
use App\Models\Colis;
use App\Models\Passager;
use App\Models\Succursale;
use App\Models\Voyageur;
use Illuminate\Http\Request;

final class PublicVerificationController
{
    public function __invoke(Request $request)
    {
        $reference = strtoupper(trim($request->validate(['reference'=>'required|string|max:40'])['reference']));
        if (preg_match('/^MOT-[A-F0-9]{12}$/D', $reference)) {
            $result = $this->parcel($reference);
        } elseif (preg_match('/^MTK-[A-F0-9]{16}$/D', $reference)) {
            $result = $this->ticket($reference);
        } else {
            abort(422, 'Utilisez la référence MOT du colis ou MTK du billet.');
        }
        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    private function parcel(string $code): array
    {
        $parcel = Colis::where('CodeColis',$code)->first();
        abort_unless($parcel, 404, 'Référence introuvable.');
        $trip = $parcel->courses()->where('courses.statut_enum','!=','annulee')
            ->latest('courses_colis.created_at')->first();
        $state = match ($parcel->statut_enum) {
            'recupere'=>'recupere',
            'livre'=>'remise_validee',
            'en_transit'=>$parcel->recu_le ? 'disponible' : 'en_transit',
            'enregistre'=>$trip ? 'affecte' : 'enregistre',
            default=>'indisponible',
        };
        $destination = $parcel->destination ?? $trip?->destination;
        $origin = $trip?->origine ?? Succursale::find($parcel->Idsuccursale);
        return [
            'type'=>'colis','etat'=>$state,'agence'=>Agence::find($parcel->Idagence)?->nom,
            'depart'=>$origin?->ville,'arrivee'=>$destination?->ville,
            'guichet'=>$destination?->nom,'adresse'=>$destination?->adresse,
            'recu_le'=>$parcel->recu_le,'enregistre_le'=>$parcel->created_at,
        ];
    }

    private function ticket(string $code): array
    {
        $person = Voyageur::where('billet',$code)->first();
        $booking = $person ? Passager::without('voyageurs')->find($person->Idpassager) : null;
        $trip = $booking?->course;
        abort_unless($trip, 404, 'Référence introuvable.');
        $state = match (true) {
            (bool)$booking->annule_le, (bool)$booking->expire_le, $trip->statut_enum === 'annulee'=>'annule',
            (bool)$person->embarque_le=>'utilise',
            $trip->statut_enum !== 'en_attente'=>'clos',
            !$person->nom, $trip->type_course === 'colis'=>'indisponible',
            default=>'valide',
        };
        return [
            'type'=>'billet','etat'=>$state,'agence'=>$booking->agence?->nom,
            'depart'=>$trip->origine?->ville ?: $trip->AdresseDepart,
            'arrivee'=>$trip->destination?->ville ?: $trip->AdresseArrive,
            'depart_le'=>$trip->departureTime,'siege'=>$person->siege,
        ];
    }
}
