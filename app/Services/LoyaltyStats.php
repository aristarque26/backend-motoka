<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class LoyaltyStats
{
    public static function snapshot(int $agency): array
    {
        $now=now();
        // Aggregate allocations first: one credit may fund several bookings.
        $allocations=DB::table('utilisations_fidelite as u')
            ->join('passagers as p','p.Idpassager','=','u.Idpassager')
            ->where('p.Idagence',$agency)->whereNull('p.annule_le')
            ->where(fn($q)=>$q->whereNotNull('p.billet')->orWhere('p.echeance_le','>',$now))
            ->groupBy('u.credit_id')->select('u.credit_id')
            ->selectRaw('SUM(CASE WHEN p.billet IS NULL THEN u.points ELSE 0 END) as held')
            ->selectRaw('SUM(CASE WHEN p.billet IS NOT NULL THEN u.points ELSE 0 END) as spent');

        $balance=DB::table('credits_fidelite as f')->where('f.Idagence',$agency)
            ->leftJoinSub($allocations,'d','d.credit_id','=','f.id')
            ->selectRaw('SUM(f.points) as issued, SUM(d.held) as held, SUM(d.spent) as spent')
            ->selectRaw('SUM(CASE WHEN f.expire_le <= ? THEN f.points - COALESCE(d.held,0) - COALESCE(d.spent,0) ELSE 0 END) as expired',[$now])
            ->first();
        $points=['distribues'=>(int)$balance->issued,'reserves'=>(int)$balance->held,
            'consommes'=>(int)$balance->spent,'expires'=>(int)$balance->expired];
        $points['disponibles']=$points['distribues']-$points['reserves']-$points['consommes']-$points['expires'];

        $trips=DB::table('credits_fidelite')->where('Idagence',$agency)
            ->groupBy('traveller_id')->select('traveller_id')->selectRaw('COUNT(DISTINCT Idcource) as voyages');
        $counts=DB::query()->fromSub(clone $trips,'m')
            ->selectRaw('COUNT(*) as membres, SUM(CASE WHEN voyages >= 2 THEN 1 ELSE 0 END) as revenus')->first();
        $top=DB::query()->fromSub($trips,'m')->join('travellers as t','t.id','=','m.traveller_id')
            ->orderByDesc('m.voyages')->orderBy('t.nom')->orderBy('t.id')->limit(10)
            ->get(['t.nom','m.voyages'])->map(fn($row)=>['nom'=>$row->nom,'voyages'=>(int)$row->voyages]);

        // Count each ticket once, even when it used several different credits.
        $tickets=DB::table('passagers')->where('Idagence',$agency)->whereNull('annule_le')
            ->whereNotNull('billet')->whereNotNull('avantage')
            ->select(['avantage->id as offre','avantage->nom as nom','avantage->version as version_offre',
                'avantage->remise as remise']);
        $totals=DB::query()->fromSub(clone $tickets,'b')
            ->selectRaw('COUNT(*) as billets, SUM(CAST(remise AS DECIMAL(20,0))) as total')->first();
        $offers=DB::query()->fromSub($tickets,'b')->groupBy('offre','version_offre','nom')
            ->select(['offre','nom','version_offre'])->selectRaw('COUNT(*) as utilisations')
            ->selectRaw('SUM(CAST(remise AS DECIMAL(20,0))) as montant')
            ->orderByDesc('utilisations')->orderByDesc('montant')->orderBy('offre')->orderBy('version_offre')
            ->limit(10)->get()->map(fn($row)=>['id'=>(int)$row->offre,'version'=>(int)$row->version_offre,
                'nom'=>$row->nom,'utilisations'=>(int)$row->utilisations,'remise_centimes'=>(int)$row->montant]);

        return ['calcule_le'=>$now->toISOString(),'membres'=>(int)$counts->membres,
            'membres_reguliers'=>(int)$counts->revenus,
            'taux_retour'=>$counts->membres?round(100*$counts->revenus/$counts->membres,1):null,
            'points'=>$points,'billets'=>(int)$totals->billets,'remises_centimes'=>(int)$totals->total,
            'voyageurs'=>$top,'recompenses'=>$offers];
    }
}
