<?php

namespace App\Http\Controllers\API;

use App\Models\Traveller;
use App\Services\Loyalty;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class LoyaltyController
{
    private function agency(Request $r,int $id)
    {
        $user=$r->user();
        abort_unless($user->role_enum==='superAdmin' ||
            ($user->role_enum==='adminAgence' && $user->Idagence==$id),403);
        return DB::table('agences')->where('Idagence',$id);
    }

    public function stats(Request $r,int $id)
    {
        $this->agency($r,$id)->firstOrFail(['Idagence']);
        $stats=DB::transaction(fn()=>\App\Services\LoyaltyStats::snapshot($id));
        return response()->json($stats)->header('Cache-Control','private, no-store');
    }

    public function show(Request $r,int $id)
    {
        $agency=$this->agency($r,$id)->firstOrFail(['programme_fidelite']);
        return response()->json(Loyalty::settings($agency->programme_fidelite));
    }

    public function save(Request $r,int $id)
    {
        $query=$this->agency($r,$id);
        $r->validate(['actif'=>'required|boolean','points'=>'required|integer|between:1,1000',
            'mois'=>'required|integer|between:0,60','version'=>'required|integer|min:0']);
        return DB::transaction(function() use ($r,$query) {
            $agency=$query->lockForUpdate()->firstOrFail(['programme_fidelite']);
            $version=Loyalty::settings($agency->programme_fidelite)['version'];
            abort_if($version!==$r->integer('version'),409,'Programme modifié. Rechargez avant de réessayer.');
            $rules=['actif'=>$r->boolean('actif'),'points'=>$r->integer('points'),
                'mois'=>$r->integer('mois'),'version'=>$version+1];
            $query->update(['programme_fidelite'=>json_encode($rules,JSON_THROW_ON_ERROR)]);
            return response()->json($rules);
        });
    }

    private function catalog(int $agency,bool $published=false)
    {
        $query=DB::table('recompenses_fidelite')->where('Idagence',$agency);
        if ($published) $query->where('active',true);
        return $query->orderBy('points')->orderBy('id')
            ->get(['id','nom','type','valeur','points','active','version'])
            ->each(function ($row) { $row->active=(bool)$row->active; });
    }

    public function rewards(Request $r,int $id)
    {
        $this->agency($r,$id)->firstOrFail(['Idagence']);
        return response()->json(['data'=>$this->catalog($id)])->header('Cache-Control','private, no-store');
    }

    public function saveReward(Request $r,int $id,?int $reward=null)
    {
        abort_if($reward===0,404);
        $agency=$this->agency($r,$id);
        $limit=$r->input('type')==='pourcentage'?99:100000000;
        $data=$r->validate([
            'nom'=>'required|string|max:80',
            'type'=>'required|in:pourcentage,montant,gratuit',
            'points'=>'required|integer|between:1,1000000',
            'valeur'=>$r->input('type')==='gratuit'?'prohibited':"required|integer|between:1,$limit",
            'active'=>'required|boolean',
            'version'=>$reward?'required|integer|min:1':'prohibited',
        ]);
        return DB::transaction(function() use ($agency,$data,$id,$reward) {
            $agency->lockForUpdate()->firstOrFail(['Idagence']);
            $values=['nom'=>trim($data['nom']),'type'=>$data['type'],'valeur'=>$data['type']==='gratuit'?null:$data['valeur'],
                'points'=>$data['points'],'active'=>$data['active'],'updated_at'=>now()];
            if ($reward) {
                $row=DB::table('recompenses_fidelite')->where('Idagence',$id)->where('id',$reward);
                $current=$row->lockForUpdate()->firstOrFail(['version']);
                abort_if((int)$data['version']!==(int)$current->version,409,'Récompense modifiée. Rechargez le catalogue.');
                $row->update($values+['version'=>$current->version+1]);
            } else {
                DB::table('recompenses_fidelite')->insert($values+['Idagence'=>$id,'created_at'=>now()]);
            }
            return response()->json(['data'=>$this->catalog($id)],$reward?200:201);
        });
    }

    private function owner(Request $r): Traveller
    {
        $user=$r->user();
        abort_unless($user instanceof Traveller && $user->tokenCan('voyageur'),403);
        return $user;
    }

    private function feed(Traveller $user)
    {
        return response()->json(\App\Services\LoyaltyAlerts::forUser($user))
            ->header('Cache-Control','private, no-store');
    }

    public function alerts(Request $r)
    {
        return $this->feed($this->owner($r)->fresh());
    }

    public function updateAlerts(Request $r)
    {
        $id=$this->owner($r)->id;
        $data=$r->validate([
            'preferences'=>'required_without:lus|array:gain,disponible,proche,expiration,utilisation,restitution',
            'preferences.*'=>'boolean',
            'lus'=>'required_without:preferences|array|list|max:30',
            'lus.*'=>'required|string|max:100|alpha_dash:ascii',
        ]);
        $user=DB::transaction(function() use ($id,$data) {
            $user=Traveller::lockForUpdate()->findOrFail($id);
            $settings=$user->alertes_fidelite??[];
            $settings['preferences']=array_replace($settings['preferences']??[],
                array_map('boolval',$data['preferences']??[]));
            $settings['lus']=array_slice(array_values(array_unique(array_merge(
                $data['lus']??[],$settings['lus']??[]))),0,200);
            $user->alertes_fidelite=$settings;
            $user->save();
            return $user;
        });
        return $this->feed($user);
    }

    public function wallet(Request $r)
    {
        $user=$this->owner($r);
        $r->validate(['agence'=>'sometimes|integer|min:1','page'=>'sometimes|integer|min:1']);
        $now=now();
        $credits=\App\Services\Redemption::credits($user->id,$now);
        $cards=(clone $credits)->join('agences as a','a.Idagence','=','f.Idagence')
            ->groupBy('a.Idagence','a.nom')->orderBy('a.nom')->orderBy('a.Idagence')
            ->select('a.Idagence as id','a.nom')
            ->selectRaw('SUM(CASE WHEN f.expire_le IS NULL OR f.expire_le > ? THEN f.points - COALESCE(debits.total,0) ELSE 0 END) as solde',[$now])
            ->get();
        foreach ($cards as $card) $card->solde=(int)$card->solde;
        $selected=$r->filled('agence')?$r->integer('agence'):$cards->first()?->id;
        $page=$credits->where('f.Idagence',$selected)->join('courses as c','c.Idcource','=','f.Idcource')
            ->orderByDesc('f.id')->paginate(10,['f.id','f.points',DB::raw('COALESCE(debits.total,0) as utilises'),'f.credite_le','f.expire_le','c.nomCourse as course']);
        foreach ($page as $row) {
            $row->expire=$row->expire_le!==null && $row->expire_le<=$now->toDateTimeString();
            foreach (['credite_le','expire_le'] as $key) {
                if ($row->$key) $row->$key=\Illuminate\Support\Carbon::parse($row->$key,'UTC')->toISOString();
            }
        }
        $card=$cards->firstWhere('id',$selected);
        $enabled=$card && Loyalty::settings(DB::table('agences')->where('Idagence',$selected)
            ->value('programme_fidelite'))['actif'];
        $rewards=$enabled?$this->catalog($selected,true)->map(function ($row) use ($card) {
            return ['id'=>$row->id,'nom'=>$row->nom,'type'=>$row->type,'valeur'=>$row->valeur,
                'points'=>$row->points,'manquants'=>max(0,$row->points-$card->solde)];
        }):[];
        return response()->json(['cartes'=>$cards,'agence'=>$selected,'programme_actif'=>$enabled,
            'recompenses'=>$rewards]+$page->toArray())
            ->header('Cache-Control','private, no-store');
    }
}
