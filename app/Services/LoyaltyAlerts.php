<?php

namespace App\Services;

use App\Models\Traveller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class LoyaltyAlerts
{
    public static function forUser(Traveller $user): array
    {
        $owner=$user->id;
        $now=now();
        $since=$now->copy()->subDays(30)->toDateTimeString();
        $end=$now->copy()->addDays(7)->toDateTimeString();
        $settings=$user->alertes_fidelite??[];
        $prefs=($settings['preferences']??[])+array_fill_keys(
            ['gain','disponible','proche','expiration','utilisation','restitution'],true);
        $read=array_flip($settings['lus']??[]);
        $items=[];
        $reminders=[];
        $add=function(string $type,string $key,$agency,string $message,?string $date=null)
            use (&$items,$prefs,$read) {
            if (!$prefs[$type]) return;
            $id=$type.'-'.$key;
            $items[]=['id'=>$id,'type'=>$type,'agence'=>$agency->nom,'message'=>$message,
                'date'=>$date?Carbon::parse($date,'UTC')->toISOString():null,'lu'=>isset($read[$id])];
        };

        $credits=Redemption::credits($owner,$now)->join('agences as a','a.Idagence','=','f.Idagence')
            ->where(fn($q)=>$q->whereNull('f.expire_le')->orWhere('f.expire_le','>',$now)
                ->orWhere('f.credite_le','>=',$since))
            ->select(['f.id','f.Idagence','f.points','f.credite_le','f.expire_le','a.nom','a.programme_fidelite'])
            ->selectRaw('f.points - COALESCE(debits.total,0) as restant')
            ->orderByDesc('f.id')->get()->groupBy('Idagence');
        $offers=DB::table('recompenses_fidelite')->whereIn('Idagence',$credits->keys())->where('active',true)
            ->orderBy('points')->orderBy('id')->get()->groupBy('Idagence');

        foreach ($credits as $agency=>$rows) {
            $card=$rows->first();
            $rules=Loyalty::settings($card->programme_fidelite);
            $balance=0;
            $expiring=[];
            foreach ($rows as $credit) {
                if ($credit->credite_le>=$since) {
                    $add('gain',(string)$credit->id,$card,"+$credit->points points crédités après votre voyage.",$credit->credite_le);
                }
                if ($credit->restant<=0 || ($credit->expire_le && $credit->expire_le<=$now->toDateTimeString())) continue;
                $balance+=(int)$credit->restant;
                if (!$prefs['expiration'] || !$credit->expire_le) continue;
                $expiry=Carbon::parse($credit->expire_le,'UTC')->setTimezone('Africa/Lubumbashi');
                $day=$expiry->toDateString();
                if ($credit->expire_le<=$end) {
                    $expiring[$day]=($expiring[$day]??0)+(int)$credit->restant;
                }
                $alarm=$expiry->copy()->subDay()->setTime(9,0);
                if ($alarm->gt($now)) $reminders[$day]=$alarm->utc()->toISOString();
            }
            foreach ($expiring as $day=>$points) {
                $date=Carbon::parse($day)->format('d/m/Y');
                $add('expiration',"$agency-$day",$card,"$points points arrivent à expiration le $date.");
            }
            if (!$rules['actif']) continue;
            foreach ($offers->get($agency,[]) as $offer) {
                $missing=$offer->points-$balance;
                $key=$offer->id.'-'.$offer->version;
                if ($missing<=0) {
                    $add('disponible',$key,$card,"$offer->nom · Récompense accessible pour $offer->points points.");
                } else {
                    if ($missing<=$rules['points']) {
                        $add('proche',$key,$card,"Encore $missing points pour accéder à « $offer->nom ».");
                    }
                    break;
                }
            }
        }

        $bookings=DB::table('passagers as p')->join('agences as a','a.Idagence','=','p.Idagence')
            ->where('p.traveller_id',$owner)->whereNotNull('p.avantage')
            ->where(fn($q)=>$q->where('p.updated_at','>=',$since)->orWhere('p.echeance_le','>=',$since)
                ->orWhere('p.annule_le','>=',$since))
            ->get(['p.Idpassager','p.avantage','p.billet','p.annule_le','p.expire_le','p.echeance_le','p.created_at','a.nom']);
        $parts=DB::table('utilisations_fidelite as u')->join('credits_fidelite as f','f.id','=','u.credit_id')
            ->where('f.traveller_id',$owner)->whereIn('u.Idpassager',$bookings->pluck('Idpassager'))
            ->get(['u.Idpassager','u.points','f.expire_le'])->groupBy('Idpassager');
        foreach ($bookings as $row) {
            $id=$row->Idpassager;
            $offer=json_decode($row->avantage,true);
            $release=$row->expire_le??$row->annule_le;
            if (!$row->billet && $row->echeance_le && $row->echeance_le<=$now->toDateTimeString())
                $release=$release?min($release,$row->echeance_le):$row->echeance_le;
            if ($release && $release>=$since) {
                $amount=$parts->get($id,collect())->filter(fn($p)=>!$p->expire_le || $p->expire_le>$release)->sum('points');
                if ($amount>0) $add('restitution',(string)$id,$row,"$amount points restitués · Réservation #$id.",$release);
            } elseif (!$release && $row->billet && ($offer['emis_le']??$row->created_at)>=$since) {
                $add('utilisation',(string)$id,$row,$offer['points'].' points utilisés pour « '.$offer['nom'].' » · #'.$id.'.',
                    $offer['emis_le']??$row->created_at);
            }
        }
        ksort($reminders);
        $feed=collect($items)->sortBy([
            ['lu','asc'],
            fn($a,$b)=>($b['type']==='expiration')<=>($a['type']==='expiration'),
            ['date','desc'],['id','asc'],
        ])->take(30)->values();
        return ['preferences'=>$prefs,'data'=>$feed,'rappels'=>array_slice(array_values($reminders),0,10)];
    }
}
