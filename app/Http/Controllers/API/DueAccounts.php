<?php
namespace App\Http\Controllers\API;

use App\Models\Depense;
use App\Services\DueLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

trait DueAccounts
{
    public function dues(Request $r)
    {
        [$agency,$branch] = $this->scope($r);
        $r->validate(['filtre'=>'sometimes|in:tous,billet,colis,fournisseur,retard,solde',
            'date'=>'nullable|date_format:Y-m-d','q'=>'nullable|string|max:80','page'=>'sometimes|integer|min:1']);
        $today = now(self::ZONE)->startOfDay()->utc();
        $rows = DueLedger::rows($agency,$branch,$r->devise);
        if ($r->filled('q')) {
            $term = '%'.trim($r->q).'%';
            $rows->where(fn ($q)=>$q->where('nom','like',$term)->orWhere('code','like',$term));
        }
        if ($r->filled('date')) {
            $day = Carbon::parse($r->date,self::ZONE)->utc();
            $rows->where('echeance','>=',$day)->where('echeance','<',$day->copy()->addDay());
        }
        $pending = (clone $rows)->whereColumn('montant','>','paye');
        $totals = (clone $pending)->groupBy('nature')->selectRaw('nature,SUM(montant-paye) as reste')->pluck('reste','nature');
        $late = (clone $pending)->where('echeance','<',$today)->count();
        if ($r->filtre === 'solde') {
            $rows->where('nature','fournisseur')->whereColumn('montant','=','paye');
        } else {
            $rows = $pending;
            if ($r->filtre === 'retard') $rows->where('echeance','<',$today);
            elseif (in_array($r->filtre,['billet','colis','fournisseur'])) $rows->where('nature',$r->filtre);
        }
        $page = $rows->orderByRaw('CASE WHEN echeance IS NULL THEN 1 ELSE 0 END')
            ->orderBy('echeance')->orderBy('nature')->orderBy('id')->paginate(12);
        $page->through(function ($row) use ($today) {
            $date = $row->echeance ? Carbon::parse($row->echeance,'UTC') : null;
            $row->retard = $date && $date->lt($today) && $row->montant>$row->paye;
            $row->echeance = $date?->setTimezone(self::ZONE)->toDateString();
            foreach (['montant','paye','id'] as $field) $row->$field = (int)$row->$field;
            return $row;
        });
        return ['data'=>['a_recevoir'=>(int)($totals['billet']??0)+(int)($totals['colis']??0),
            'a_payer'=>(int)($totals['fournisseur']??0),'retards'=>$late,'lignes'=>$page]];
    }

    public function newDebt(Request $r)
    {
        return DB::transaction(function () use ($r) {
            [$agency,$branch] = $this->scope($r,true);
            $data = $r->validate(['fournisseur'=>'required|string|max:80','facture'=>'required|string|max:40',
                'centimes'=>'required|integer|min:1|max:99999999999999','echeance'=>'required|date_format:Y-m-d',
                'categorie'=>'required|in:carburant,maintenance,taxe,assurance,autre']);
            $data['echeance'] = Carbon::parse($data['echeance'],self::ZONE)->utc();
            $data += ['Idagence'=>$agency,'Idsuccursale'=>$branch,'agent'=>$r->user()->id,
                'devise'=>$r->devise,'created_at'=>now()];
            try {
                $id = DB::table('dettes_fournisseurs')->insertGetId($data);
            } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                abort(409,'Cette facture existe déjà pour ce fournisseur.');
            }
            \App\Services\FinanceControl::log($agency,$branch,$r->devise,'Facture fournisseur',"#$id · ".$data['fournisseur'].' · '.$data['facture'],$data['centimes']);
            return response()->json(['data'=>['id'=>$id]],201);
        });
    }

    public function payDebt(Request $r,int $id)
    {
        return DB::transaction(function () use ($r,$id) {
            [$agency,$branch] = $this->scope($r,true);
            $r->validate(['reference'=>'required|string|min:8|max:32','centimes'=>'required|integer|min:1',
                'reste'=>'required|integer|min:1']);
            $debt = DB::table('dettes_fournisseurs')->where(['Idagence'=>$agency,'Idsuccursale'=>$branch,
                'devise'=>$r->devise,'id'=>$id])->lockForUpdate()->first();
            abort_unless($debt,404);
            $paid = Depense::where('dette_id',$id)->whereNull('annule_le')->sum('Montant');
            $remaining = $debt->centimes-(int)round($paid*100);
            $amount = $r->integer('centimes');
            abort_if($remaining!==$r->integer('reste') || $amount>$remaining,409,'Solde modifié ou montant trop élevé.');
            $reference = 'dette-'.$id.'-'.$r->reference;
            abort_if(Depense::where('reference_saisie',$reference)->exists(),409,'Règlement déjà enregistré.');
            abort_if(\App\Services\FinanceControl::exceeds($agency,$r->user()->id,$r->devise,$amount),
                409,'Plafond dépassé. Demandez à l’administrateur d’agence de régler la facture.');
            $this->debit($r,$agency,$branch,$amount);
            $entry = new Depense();
            $entry->dette_id = $id;
            $entry->fill(['Libelle'=>mb_substr("Facture #$id · ".$debt->fournisseur,0,50),
                'Idagence'=>$agency,'Idsuccursale'=>$branch,'devise'=>$r->devise,'Montant'=>$amount/100,
                'mode_paiement_Enum'=>'especes','typeDepense_ENUM'=>$debt->categorie,'Date_Depense'=>now(),
                'saisi_par'=>$r->user()->id,'reference_saisie'=>$reference])->save();
            return response()->json(['data'=>['IdDepense'=>$entry->getKey(),'reste'=>$remaining-$amount]],201);
        });
    }
}
