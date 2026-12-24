<?php
namespace App\Services;

use App\Models\Depense;
use Illuminate\Support\Facades\DB;

final class FinanceControl
{
    public static function log($agency,$branch,$currency,$action,$label,$amount,$reason=null,$flag=false): void
    {
        if (!$agency) return;
        $reason = $reason === null ? null : mb_substr($reason,0,255);
        DB::table('journal_financier')->insert(['Idagence'=>$agency,'Idsuccursale'=>$branch,
            'devise'=>$currency ?: 'CDF','agent'=>auth()->id(),'action'=>$action,
            'libelle'=>mb_substr($label,0,255),'centimes'=>$amount,'motif'=>$reason,
            'alerte'=>$flag,'created_at'=>now()]);
    }

    public static function entry($entry): void
    {
        $expense = $entry instanceof Depense;
        $action = $expense ? 'Dépense' : 'Recette';
        $label = $expense ? $entry->Libelle : $entry->description;
        $amount = $expense ? $entry->Montant : $entry->montant;
        $flag = false;
        if ($expense && $entry->wasRecentlyCreated && $entry->saisi_par) {
            $flag = Depense::where('Idagence',$entry->Idagence)->where('Idsuccursale',$entry->Idsuccursale)
                ->where('devise',$entry->devise)->where('saisi_par',$entry->saisi_par)
                ->where('Montant',$amount)->where('Libelle',$label)->whereNull('annule_le')
                ->where('Date_Depense',$entry->Date_Depense)->where('IdDepense','!=',$entry->getKey())->exists();
        }
        if ($entry->annule_le) $action .= ' annulée';
        elseif (!$entry->wasRecentlyCreated) $action .= ' modifiée';
        self::log($entry->Idagence,$entry->Idsuccursale,$entry->devise,$action,
            '#'.$entry->getKey().' · '.$label,(int)round($amount*100),$entry->motif_annulation,$flag);
    }

    public static function exceeds($agency,$agent,$currency,$amount): bool
    {
        $limit = DB::table('plafonds_depenses')->where(['Idagence'=>$agency,'agent'=>$agent,'devise'=>$currency])
            ->lockForUpdate()->value('centimes');
        return $limit !== null && $amount > $limit;
    }

    public static function submit(array $data)
    {
        $agency = $data['Idagence'];
        $branch = $data['Idsuccursale'];
        $currency = $data['devise'];
        $agent = $data['saisi_par'];
        $amount = (int)round($data['Montant']*100);
        $ref = $data['reference_saisie'];
        $request = DB::table('demandes_depenses')->where('reference',$ref)->lockForUpdate()->first();
        if ($request) {
            abort_if($request->agent != $agent || json_decode($request->saisie,true) != $data,
                409,'Référence déjà utilisée.');
            abort_if($request->etat === 'refuse',409,'Dépense refusée par l’agence.');
            if ($request->etat === 'approuve') return null;
            $id = $request->id;
        } else {
            if (!self::exceeds($agency,$agent,$currency,$amount)) return null;
            if (Depense::where('reference_saisie',$ref)->exists()) return null;
            \App\Models\CashDay::guardEntry($branch,$currency,$data['Date_Depense']);
            $id = DB::table('demandes_depenses')->insertGetId(['Idagence'=>$agency,'Idsuccursale'=>$branch,
                'devise'=>$currency,'agent'=>$agent,'reference'=>$ref,'saisie'=>json_encode($data,JSON_THROW_ON_ERROR),'created_at'=>now()]);
            self::log($agency,$branch,$currency,'Validation demandée',"#$id · ".$data['Libelle'],$amount);
            Inbox::approval($agency,$id,null,'Dépense à valider',$currency);
        }
        return response()->json(['success'=>true,'data'=>['demande'=>$id,'etat'=>'attente']],202);
    }
}
