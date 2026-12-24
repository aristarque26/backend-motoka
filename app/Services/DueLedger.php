<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

final class DueLedger
{
    public const ZONE = 'Africa/Lubumbashi';

    public static function rows(?int $agency=null, ?int $branch=null, ?string $currency=null)
    {
        $paid = DB::table('depenses')->whereNotNull('dette_id')->whereNull('annule_le')
            ->groupBy('dette_id')->selectRaw('dette_id, SUM(ROUND(Montant*100)) as verse');
        $debts = DB::table('dettes_fournisseurs as d')->leftJoinSub($paid,'p','p.dette_id','=','d.id')
            ->selectRaw("d.Idagence as agence,d.Idsuccursale as branche,d.devise,'fournisseur' as nature,
                d.id,d.fournisseur as nom,d.facture as code,d.echeance,d.centimes as montant,COALESCE(p.verse,0) as paye,NULL as course");
        $tickets = DB::table('passagers as b')->join('courses as c','c.Idcource','=','b.Idcource')
            ->whereNotNull('b.billet')->whereNotNull('b.tarif_unitaire')->whereNull('b.annule_le')
            ->whereNull('b.expire_le')->where('c.statut_enum','!=','annulee')
            ->selectRaw("c.Idagence,c.Idsuccursale,COALESCE(b.devise,'CDF'),'billet',b.Idpassager,b.nomPassager,
                c.nomCourse,COALESCE(c.depart_confirme_le,c.departureTime),
                ROUND(b.tarif_unitaire*100)*b.nombre_sieges,ROUND(COALESCE(b.tarif_paye,0)*100),c.Idcource");
        $parcels = DB::table('colis')->whereNotNull('payeur')->whereNotNull('prix')
            ->whereIn('statut_enum',['enregistre','en_transit','livre'])
            ->selectRaw("Idagence,COALESCE(Idsuccursale_reception,Idsuccursale),devise,'colis',Idcolis,
                CASE WHEN payeur='expediteur' THEN nomExpediteur ELSE nomDestinateur END,
                CodeColis,NULL,ROUND(prix*100),COALESCE(paye_centimes,0),NULL");
        return DB::query()->fromSub($debts->unionAll($tickets)->unionAll($parcels),'ledger')
            ->when($agency,fn ($q)=>$q->where('agence',$agency))
            ->when($branch,fn ($q)=>$q->where('branche',$branch))
            ->when($currency,fn ($q)=>$q->where('devise',$currency));
    }

    public static function reminders(): void
    {
        $today = now(self::ZONE)->startOfDay();
        $groups = self::rows()->whereColumn('montant','>','paye')->where('echeance','<',$today->copy()->utc())
            ->whereNotNull('branche')->groupBy('agence','branche','devise')
            ->selectRaw('agence,branche,devise,COUNT(*) as nombre')->get();
        foreach ($groups as $row) {
            Inbox::overdue($row,$today->toDateString());
        }
    }
}
