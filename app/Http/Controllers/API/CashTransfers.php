<?php

namespace App\Http\Controllers\API;

use App\Models\CashDay;
use App\Models\Succursale;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

trait CashTransfers
{
    private function transferMovements($agency,$currency,$start,$end,$branches,$move): void
    {
        $base = DB::table('transferts_caisse')->where(['Idagence'=>$agency,'devise'=>$currency]);
        foreach (['envoi'=>'envoyes','decision'=>'recus','retour'=>'retours'] as $step=>$key) {
            $side = $step === 'decision' ? 'destination' : 'origine';
            $query = (clone $base)->whereIn($side,$branches)->where($step.'_le','>=',$start)->where($step.'_le','<',$end);
            if ($step === 'decision') $query->where('etat','recu');
            foreach ($query->cursor() as $row) {
                $move($row->$side,$row->{$step.'_par'},'especes',$key,$row->centimes);
            }
        }
    }

    private function central(Request $r): bool
    {
        return $r->user()->role_enum === 'superAdmin' ||
            ($r->user()->role_enum === 'adminAgence' && !$r->user()->Idsuccursale);
    }

    public function transfers(Request $r)
    {
        [$agency,$branch] = $this->scope($r);
        $desk = null;
        if ($branch) {
            $summary = $this->report($r,$agency,$branch,[$branch=>''])['succursales'][0];
            $session = $summary['session'];
            $desk = ['theorique'=>$summary['theorique'],'compte'=>$session?->compte,
                'ouverte'=>$session !== null && !$session->ferme_le];
        }
        $r->validate(['page'=>'sometimes|integer|min:1','filtre'=>'sometimes|in:actifs,historique']);
        $base = DB::table('transferts_caisse')->where(['Idagence'=>$agency,'devise'=>$r->devise])
            ->when($branch,fn ($q)=>$q->where(fn ($s)=>$s->where('origine',$branch)->orWhere('destination',$branch)));
        $active = ['demande','envoye','refuse'];
        $query = clone $base;
        if ($r->filtre === 'historique') $query->whereNotIn('etat',$active);
        else $query->whereIn('etat',$active);
        $page = $query->latest('id')->paginate(15);
        $branches = Succursale::where('Idagence',$agency)->orderBy('nom')->get(['Idsuccursale','nom','ville']);
        $agents = $page->getCollection()->flatMap(fn ($item)=>[$item->creation_par,$item->envoi_par,$item->decision_par,$item->retour_par])->filter()->unique();
        $totals = (clone $base)->whereIn('etat',$active)->groupBy('origine','etat')
            ->selectRaw('origine, etat, SUM(centimes) AS montant')->get();
        foreach ($page->items() as $item) {
            foreach (['creation_le','envoi_le','decision_le','retour_le'] as $field) {
                if ($item->$field) $item->$field = \Illuminate\Support\Carbon::parse($item->$field)->toISOString();
            }
        }
        return response()->json([
            'data'=>$page,'succursales'=>$branches,'agents'=>User::whereIn('id',$agents)->pluck('name','id'),
            'caisse'=>$desk,'par_origine'=>$totals,
            'a_reverser'=>(int)$totals->where('etat','demande')->sum('montant'),
            'en_transit'=>(int)$totals->where('etat','!=','demande')->sum('montant'),
            'recu_siege'=>(int)(clone $base)->whereNull('destination')->where('etat','recu')->sum('centimes'),
        ])->header('Cache-Control','private, no-store');
    }

    private function assertTransferDay(Request $r): void
    {
        abort_unless($r->jour === now(self::ZONE)->toDateString(),409,'Actualisez la journée de caisse.');
    }

    private function openDesk(Request $r,int $id): void
    {
        $this->assertTransferDay($r);
        abort_unless(CashDay::where(['jour'=>$r->jour,'devise'=>$r->devise,'Idsuccursale'=>$id])
            ->whereNull('ferme_le')->lockForUpdate()->first(),409,'Ouvrez la caisse du jour dans cette devise.');
    }

    private function debit(Request $r,int $agency,int $id,int $amount): void
    {
        $this->openDesk($r,$id);
        $balance = $this->report($r,$agency,$id,[$id=>''])['total']['theorique'];
        abort_if($amount > $balance,409,'Espèces insuffisantes dans cette caisse.');
    }

    public function transfer(Request $r)
    {
        $in = $r->validate(['action'=>'required|in:demander,envoyer','destination'=>'nullable|integer|min:1',
            'centimes'=>'required|integer|min:1|max:999999999999999','reference'=>'required|string|min:8|max:64|alpha_dash:ascii',
            'motif'=>'required|string|min:3|max:255']);
        return DB::transaction(function () use ($r,$in) {
            [$agency,$from] = $this->scope($r,true);
            $actor = $r->user()->id;
            $to = $r->integer('destination') ?: null;
            $request = $in['action'] === 'demander';
            abort_if($request && !$this->central($r),403);
            abort_if($request && $to,422,'Un reversement demandé est destiné au siège.');
            abort_if($to && ($to === $from || !Succursale::where('Idagence',$agency)->whereKey($to)->exists()),
                422,'Choisissez une autre succursale de la même agence.');
            $fields = ['Idagence'=>$agency,'origine'=>$from,'destination'=>$to,'devise'=>$r->devise,
                'centimes'=>$r->integer('centimes'),'motif'=>$in['motif'],'reference'=>$in['reference'],'creation_par'=>$actor];
            $prior = DB::table('transferts_caisse')->where(['Idagence'=>$agency,'reference'=>$in['reference']])->first();
            if ($prior) {
                foreach ($fields as $key=>$value) abort_if((string)$prior->$key !== (string)$value,409,'Référence déjà utilisée.');
                abort_if((bool)$prior->demande_siege !== $request,409,'Référence déjà utilisée.');
                return ['data'=>$prior];
            }
            $this->assertTransferDay($r);
            if (!$request && !$to) {
                abort_if($this->central($r),403,'Le siège doit demander le reversement au guichet.');
                abort_if(DB::table('transferts_caisse')->where(['origine'=>$from,'devise'=>$r->devise,'etat'=>'demande'])->exists(),
                    409,'Une demande du siège existe déjà. Ouvrez les transferts en cours pour la traiter.');
            }
            if (!$request) $this->debit($r,$agency,$from,$fields['centimes']);
            $now = now();
            $id = DB::table('transferts_caisse')->insertGetId($fields + ['etat'=>$request?'demande':'envoye',
                'demande_siege'=>$request,'creation_le'=>$now,'envoi_par'=>$request?null:$actor,'envoi_le'=>$request?null:$now]);
            $created = DB::table('transferts_caisse')->find($id);
            \App\Services\FinanceControl::log($agency,$created->origine,$created->devise,$request?'Reversement demandé':'Transfert envoyé',
                "Transfert #$id",$created->centimes,$created->motif);
            \App\Services\Inbox::transfer($created);
            return response()->json(['data'=>$created],201);
        },3);
    }

    public function decide(Request $r,int $id)
    {
        $in = $r->validate(['action'=>'required|in:envoyer,confirmer,refuser,annuler,retour',
            'centimes'=>'required|integer|min:1','motif'=>'required_if:action,refuser,annuler|nullable|string|min:3|max:255']);
        return DB::transaction(function () use ($r,$id,$in) {
            [$agency,$branch] = $this->scope($r,$in['action']==='envoyer');
            $this->assertTransferDay($r);
            $actor = $r->user()->id;
            $action = $in['action'];
            $row = DB::table('transferts_caisse')->where(['Idagence'=>$agency,'devise'=>$r->devise,'id'=>$id])->lockForUpdate()->first();
            abort_unless($row,404);
            $receiving = in_array($action,['confirmer','refuser']);
            $desk = $receiving ? $row->destination : $row->origine;
            if ($action === 'annuler' || !$desk) abort_unless($this->central($r),403);
            elseif (!$this->central($r)) abort_unless($branch === $desk,403);
            if ($receiving && $desk) abort_unless($branch === $desk,403,'Sélectionnez le guichet destinataire.');
            if ($action === 'retour') abort_unless($branch === $row->origine,403);
            if ($action === 'envoyer') abort_if($this->central($r),403,'La succursale doit confirmer son envoi.');
            if ($receiving) abort_if($actor === $row->envoi_par,403,'Un autre agent doit confirmer la réception.');
            abort_if($row->centimes != $in['centimes'],409,'Le montant doit correspondre au transfert.');
            [$before,$after,$step] = match ($action) {
                'envoyer'=>['demande','envoye','envoi'],
                'confirmer'=>['envoye','recu','decision'],
                'refuser'=>['envoye','refuse','decision'],
                'annuler'=>['demande','annule','decision'],
                'retour'=>['refuse','retourne','retour'],
            };
            if ($row->etat === $after && $row->{$step.'_par'} === $actor) return ['data'=>$row];
            abort_if($row->etat !== $before,409,'Ce transfert a changé. Actualisez la liste.');
            if ($desk && in_array($action,['envoyer','confirmer','retour'])) {
                Succursale::where('Idagence',$agency)->whereKey($desk)->lockForUpdate()->firstOrFail();
                if ($action === 'envoyer') $this->debit($r,$agency,$desk,$row->centimes);
                else $this->openDesk($r,$desk);
            }
            $changes = ['etat'=>$after,$step.'_par'=>$actor,$step.'_le'=>now()];
            if (in_array($action,['refuser','annuler'])) $changes['justification']=$in['motif'];
            DB::table('transferts_caisse')->where('id',$id)->update($changes);
            $updated = DB::table('transferts_caisse')->find($id);
            \App\Services\FinanceControl::log($agency,$desk,$r->devise,'Transfert · '.$action,"Transfert #$id",$row->centimes,$in['motif']??null);
            \App\Services\Inbox::transfer($updated);
            return ['data'=>$updated];
        },3);
    }
}
