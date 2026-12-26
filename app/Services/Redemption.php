<?php

namespace App\Services;

use App\Models\Passager;
use Illuminate\Support\Facades\DB;

final class Redemption
{
    // An unissued reservation holds its points only until its counter deadline.
    public static function credits(int $owner,$now)
    {
        $used=DB::table('utilisations_fidelite as u')->join('passagers as p','p.Idpassager','=','u.Idpassager')
            ->where('p.traveller_id',$owner)->whereNull('p.annule_le')
            ->where(fn($q)=>$q->whereNotNull('p.billet')->orWhere('p.echeance_le','>',$now))
            ->groupBy('u.credit_id')->selectRaw('u.credit_id, SUM(u.points) as total');
        return DB::table('credits_fidelite as f')->where('f.traveller_id',$owner)
            ->leftJoinSub($used,'debits','debits.credit_id','=','f.id');
    }

    private static function available(int $owner,int $agency)
    {
        $now=now();
        return self::credits($owner,$now)->where('f.Idagence',$agency)
            ->where(fn($q)=>$q->whereNull('f.expire_le')->orWhere('f.expire_le','>',$now))
            ->orderByRaw('CASE WHEN f.expire_le IS NULL THEN 1 ELSE 0 END')
            ->orderBy('f.expire_le')->orderBy('f.id')
            ->selectRaw('f.id, f.points - COALESCE(debits.total,0) as restant')->get();
    }

    private static function quote($offer,int $base): array
    {
        $discount=match($offer->type) {
            'pourcentage'=>intdiv($base*$offer->valeur+50,100),
            'montant'=>min($base,100*$offer->valeur),
            'gratuit'=>$base,
        };
        return ['id'=>$offer->id,'version'=>$offer->version,'nom'=>$offer->nom,'points'=>$offer->points,
            'initial'=>$base,'remise'=>$discount,'net'=>$base-$discount];
    }

    public static function options(int $owner,int $agency,$price): array
    {
        $base=(int)round($price*100);
        if ($base<=0 || !Loyalty::settings(DB::table('agences')->where('Idagence',$agency)
            ->value('programme_fidelite'))['actif']) return [];
        $balance=self::available($owner,$agency)->sum('restant');
        return DB::table('recompenses_fidelite')->where('Idagence',$agency)->where('active',true)
            ->where('points','<=',$balance)->orderBy('points')->orderBy('id')->get()
            ->map(fn($offer)=>self::quote($offer,$base)+['solde'=>$balance])
            ->filter(fn($quote)=>$quote['remise']>0)->values()->all();
    }

    // Caller locks traveller, course and booking in this order within one transaction.
    public static function apply(Passager $row,array $choice): void
    {
        abort_if($row->nombre_sieges!==1 || $row->devise!=='CDF' || !$row->au_guichet ||
            $row->annule_le || $row->billet || $row->tarif_paye>0 || !$row->echeance_le?->isFuture(),
            409,'Une réservation individuelle en attente est requise.');
        if ($row->avantage) {
            self::checkChoice($row->avantage,$choice);
            return;
        }
        $rules=DB::table('agences')->where('Idagence',$row->Idagence)->sharedLock()->value('programme_fidelite');
        $offer=DB::table('recompenses_fidelite')->where('Idagence',$row->Idagence)
            ->where('id',$choice['id'])->where('active',true)->sharedLock()->first();
        abort_unless(Loyalty::settings($rules)['actif'] && $offer,409,'Récompense indisponible.');
        $quote=self::quote($offer,(int)round($row->tarif_unitaire*100));
        self::checkChoice($quote,$choice);
        $left=$offer->points;
        foreach (self::available($row->traveller_id,$row->Idagence) as $credit) {
            $amount=min($left,(int)$credit->restant);
            if ($amount<=0) continue;
            DB::table('utilisations_fidelite')->insert(['Idpassager'=>$row->getKey(),
                'credit_id'=>$credit->id,'points'=>$amount]);
            $left-=$amount;
            if (!$left) break;
        }
        abort_if($left>0,409,'Solde de points insuffisant. Actualisez vos récompenses.');
        $row->avantage=$quote;
        $row->tarif_unitaire=number_format($quote['net']/100,2,'.','');
        $row->save();
    }

    public static function checkChoice(array $quote,array $choice): void
    {
        abort_if(!$quote['remise'] || $quote['id']!=$choice['id'] || $quote['version']!=$choice['version']
            || $quote['net']!=$choice['net'],409,'Offre ou tarif modifié. Actualisez votre réservation.');
    }

    public const RULES=[
        'avantage'=>'sometimes|required|array:id,version,net',
        'avantage.id'=>'required_with:avantage|integer|min:1',
        'avantage.version'=>'required_with:avantage|integer|min:1',
        'avantage.net'=>'required_with:avantage|integer|min:0',
    ];
}
