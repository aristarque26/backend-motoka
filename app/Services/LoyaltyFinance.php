<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class LoyaltyFinance
{
    private const ZERO = [
        'brut'=>0,'remises'=>0,'net'=>0,'offerts'=>0,'valeur_offerts'=>0,
        'encaisse_net'=>0,'remboursements'=>0,'points_restitues'=>0,'points_perimes'=>0,
        'anomalies'=>0,
    ];

    // Group by departure, not payment date. Keep the accounting ledger separate from ticket prices.
    public static function report(array $scope,?string $start,?string $end,int $page,bool $alertsOnly): array
    {
        $now=now()->toDateTimeString();
        $query=DB::table('courses')->where($scope)
            ->whereExists(fn($q)=>$q->from('passagers as p')->whereColumn('p.Idcource','courses.Idcource')
                ->whereColumn('p.Idagence','courses.Idagence')->whereNotNull('p.avantage')->where('p.devise','CDF'));
        if ($start) $query->where('departureTime','>=',\Illuminate\Support\Carbon::parse($start,'Africa/Lubumbashi')->utc());
        if ($end) $query->where('departureTime','<',\Illuminate\Support\Carbon::parse($end,'Africa/Lubumbashi')->addDay()->utc());
        $total=self::ZERO;
        $count=0;
        $rows=[];
        foreach ($query->select('Idcource','Idagence','nomCourse','departureTime','statut_enum')
            ->orderByDesc('departureTime')->orderByDesc('Idcource')->lazy(100)->chunk(100) as $batch) {
            $ids=$batch->pluck('Idcource')->all();
            $ledger=function(string $table,string $column) use ($scope,$ids) {
                return DB::table($table)->where($scope)->whereIn('Idcource',$ids)->whereNull('annule_le')
                    ->where('devise','CDF')->groupBy('Idcource')->select('Idcource')
                    ->selectRaw("SUM(ROUND($column * 100)) as amount")->pluck('amount','Idcource');
            };
            $income=$ledger('transactions_finances','montant');
            $expenses=$ledger('depenses','Montant');
            $bookings=DB::table('passagers')->whereIn('Idcource',$ids)->where('devise','CDF')
                ->whereNotNull('tarif_unitaire')->get(['Idpassager','Idcource','Idagence','traveller_id','avantage',
                    'billet','echeance_le','expire_le','annule_le','tarif_unitaire','tarif_paye','nombre_sieges']);
            $discounted=$bookings->whereNotNull('avantage')->pluck('Idpassager');
            $allocations=DB::table('utilisations_fidelite as u')->join('credits_fidelite as f','f.id','=','u.credit_id')
                ->whereIn('u.Idpassager',$discounted)->get(['u.Idpassager','u.credit_id','u.points','f.Idagence','f.traveller_id','f.expire_le'])
                ->groupBy('Idpassager');
            $creditIds=$allocations->flatten(1)->pluck('credit_id')->unique();
            $overspent=DB::table('utilisations_fidelite as u')
                ->join('credits_fidelite as f','f.id','=','u.credit_id')
                ->join('passagers as p','p.Idpassager','=','u.Idpassager')
                ->whereIn('u.credit_id',$creditIds)->whereNull('p.annule_le')
                ->where(fn($q)=>$q->whereNotNull('p.billet')->orWhere('p.echeance_le','>',$now))
                ->groupBy('u.credit_id','f.points')->havingRaw('SUM(u.points) > f.points')
                ->pluck('u.credit_id')->flip();
            $payments=DB::table('reglements_billets')->whereIn('Idpassager',$discounted)->groupBy('Idpassager')
                ->select('Idpassager')->selectRaw("SUM(CASE WHEN nature='remboursement' THEN centimes ELSE 0 END) as refunds")
                ->selectRaw("SUM(CASE WHEN nature='paiement' THEN centimes ELSE -centimes END) as net")
                ->get()->keyBy('Idpassager');
            $bookings=$bookings->groupBy('Idcource');
            foreach ($batch as $trip) {
                $id=$trip->Idcource;
                $row=self::ZERO;
                $warnings=[];
                foreach ($bookings->get($id,[]) as $booking) {
                    if ($booking->Idagence!=$trip->Idagence) continue;
                    $issued=$booking->billet && !$booking->annule_le;
                    $price=(int)round($booking->tarif_unitaire*100)*$booking->nombre_sieges;
                    $paid=(int)round($booking->tarif_paye*100);
                    if ($issued) {
                        $row['net']+=$price;
                        $row['encaisse_net']+=$paid;
                    }
                    if (!$booking->avantage) continue;
                    $ref=$booking->Idpassager;
                    $offer=json_decode($booking->avantage,true);
                    $remise=(int)($offer['remise']??0);
                    $payment=$payments->get($ref);
                    $row['remboursements']+=(int)($payment->refunds??0);
                    $issues=[];
                    if ($price!==($offer['net']??null) || $price+$remise!==($offer['initial']??null)
                        || $remise<=0 || $booking->nombre_sieges!==1) $issues[]='Tarif incohérent';
                    if ((int)($payment->net??0)!==$paid || $paid<0 || $paid>$price || ($booking->annule_le && $paid))
                        $issues[]='Règlements à rapprocher';
                    $parts=$allocations->get($ref,collect());
                    if (!$parts->count() || $parts->sum('points')!=($offer['points']??0) ||
                        $parts->contains(fn($p)=>$p->Idagence!=$trip->Idagence || $p->traveller_id!=$booking->traveller_id))
                        $issues[]='Débit de points incohérent';
                    if (!$booking->annule_le && ($issued || $booking->echeance_le>$now) &&
                        $parts->contains(fn($p)=>$overspent->has($p->credit_id))) $issues[]='Crédit dépassé';
                    if ($issues) {
                        $row['anomalies']++;
                        $warnings[]=['reservation'=>$ref,'motifs'=>$issues];
                    }
                    if ($issued) {
                        $row['remises']+=$remise;
                        if (!$price) {
                            $row['offerts']++;
                            $row['valeur_offerts']+=$remise;
                        }
                    } else {
                        $release=$booking->expire_le??$booking->annule_le;
                        if (!$booking->billet && $booking->echeance_le && $booking->echeance_le<=$now)
                            $release=$release?min($release,$booking->echeance_le):$booking->echeance_le;
                        if ($release) foreach ($parts as $part) {
                            $key=$part->expire_le && $part->expire_le<=$release?'points_perimes':'points_restitues';
                            $row[$key]+=$part->points;
                        }
                    }
                }
                $row['brut']=$row['net']+$row['remises'];
                if ($alertsOnly && !$row['anomalies']) continue;
                foreach ($total as $key=>$value) $total[$key]+=$row[$key];
                if (intdiv($count++,10)===$page-1) {
                    $rows[]=$row+['id'=>$id,'nom'=>$trip->nomCourse,'statut'=>$trip->statut_enum,
                        'depart'=>\Illuminate\Support\Carbon::parse($trip->departureTime,'UTC')->toISOString(),
                        'recettes_agence'=>(int)($income[$id]??0),'charges'=>(int)($expenses[$id]??0),
                        'resultat'=>(int)($income[$id]??0)-(int)($expenses[$id]??0),'alertes'=>$warnings];
                }
            }
        }
        return ['bilan'=>$total,'data'=>$rows,'total'=>$count,'current_page'=>$page,'last_page'=>max(1,(int)ceil($count/10))];
    }
}
