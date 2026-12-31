<?php

namespace App\Services;

use App\Models\Colis;
use App\Models\Passager;
use App\Models\ReglementBillet;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PaymentLedger
{
    // The caller locks the booking or parcel and resolves duplicate references first.
    private static function check(Request $request,int $paid,int $last,int $net): void
    {
        abort_if($paid!==$net,409,'Écart entre le solde et les reçus. Faites vérifier le dossier avant tout autre règlement.');
        abort_if(($request->has('paye_avant') && $request->integer('paye_avant')!==$paid)
            || ($request->has('dernier_recu') && $request->integer('dernier_recu')!==$last),
            409,'Un autre règlement a été enregistré. Vérifiez les reçus et le nouveau solde avant de confirmer.');
    }

    public static function ticket(Request $request,Passager $booking): void
    {
        $bySeat=[];
        $last=$net=0;
        foreach (ReglementBillet::where('Idpassager',$booking->getKey())->orderBy('id')->lockForUpdate()->get() as $receipt) {
            $last=(int)$receipt->id;
            $sign=$receipt->nature==='paiement'?1:-1;
            $net+=$sign*$receipt->centimes;
            foreach ($receipt->repartition as $part) {
                $key=$part['id'];
                $bySeat[$key]=($bySeat[$key]??0)+$sign*$part['centimes'];
            }
        }
        $paid=(int)round($booking->tarif_paye*100);
        self::check($request,$paid,$last,$net);
        $people=$booking->voyageurs;
        abort_if((int)$people->sum('paye_centimes')!==$paid ||
            $people->contains(fn($person)=>($bySeat[$person->id]??0)!==(int)$person->paye_centimes),
            409,'Écart entre les reçus et les montants par siège. Faites vérifier la réservation.');
    }

    public static function parcel(Request $request,Colis $parcel): void
    {
        $net=(int)($parcel->reprise_paiement['centimes']??0);
        $last=0;
        $receipts=DB::table('reglements_colis')->where('Idcolis',$parcel->getKey())
            ->orderBy('id')->lockForUpdate()->get(['id','nature','centimes','devise']);
        foreach ($receipts as $receipt) {
            abort_if($receipt->devise!==$parcel->devise,409,'Vérifiez la devise des reçus du colis.');
            $last=(int)$receipt->id;
            $net+=$receipt->nature==='paiement'?$receipt->centimes:-$receipt->centimes;
        }
        self::check($request,(int)$parcel->paye_centimes,$last,$net);
    }
}
