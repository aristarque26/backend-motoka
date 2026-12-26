<?php
namespace App\Http\Controllers\API;

use App\Models\Agence;
use App\Models\Traveller;
use App\Services\SalesRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class AgencyDirectoryController
{
    private function traveller(Request $r): Traveller
    {
        $user=$r->user();
        abort_unless($user instanceof Traveller && $user->tokenCan('voyageur'),403);
        return $user;
    }

    private function agencies()
    {
        $departures=PublicTripController::published()->select('courses.Idagence')
            ->selectRaw('COUNT(*) as nombre, MIN(courses.departureTime) as prochain')
            ->groupBy('courses.Idagence');
        return Agence::query()->joinSub($departures,'voyages','voyages.Idagence','=','agences.Idagence')
            ->select(['agences.Idagence','agences.nom','agences.couleur_primaire','agences.logo_public',
                'agences.presentation_publique','voyages.nombre','voyages.prochain']);
    }

    private function card(Agence $agency): array
    {
        return ['id'=>(int)$agency->getKey(),'nom'=>$agency->nom,'presentation'=>$agency->presentation_publique??'',
            'couleur'=>preg_match('/^#[0-9a-f]{6}$/iD',$agency->couleur_primaire??'')?$agency->couleur_primaire:'#3B82F6',
            'departs'=>(int)$agency->nombre,'prochain'=>\Illuminate\Support\Carbon::parse($agency->prochain,'UTC')->toISOString()];
    }

    public function index(Request $r)
    {
        return $this->listing($r);
    }

    private function listing(Request $r,?int $owner=null)
    {
        $r->validate(['q'=>'nullable|string|max:80','page'=>'sometimes|integer|between:1,10000']);
        $query=$this->agencies();
        if ($owner) $query->whereIn('agences.Idagence',DB::table('agences_favorites')
            ->where('traveller_id',$owner)->select('Idagence'));
        if ($r->filled('q')) {
            $term='%'.strtr(trim($r->q),['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
            $cities=PublicTripController::published()->select('courses.Idagence')
                ->whereRaw("(LOWER(d.ville) LIKE LOWER(?) ESCAPE '!' OR LOWER(f.ville) LIKE LOWER(?) ESCAPE '!')",[$term,$term]);
            $query->where(fn ($q)=>$q->whereRaw("LOWER(agences.nom) LIKE LOWER(?) ESCAPE '!'",[$term])
                ->orWhereIn('agences.Idagence',$cities));
        }
        $page=$query->orderBy('agences.nom')->orderBy('agences.Idagence')->paginate(12);
        return response()->json(['current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),
            'total'=>$page->total(),'data'=>$page->getCollection()->map(fn ($a)=>$this->card($a))])
            ->header('Cache-Control','private, no-store');
    }

    public function show(int $id)
    {
        $agency=$this->agencies()->where('agences.Idagence',$id)->firstOrFail();
        $routes=PublicTripController::published()->where('courses.Idagence',$id)
            ->select('d.ville as depart','f.ville as arrivee')->distinct()->orderBy('d.ville')->orderBy('f.ville')
            ->limit(12)->toBase()->get();
        $path="document-logos/$id.png";
        $logo=$agency->logo_public && Storage::disk('local')->exists($path)
            ? 'data:image/png;base64,'.base64_encode(Storage::disk('local')->get($path)) : null;
        return response()->json(['data'=>$this->card($agency)+['logo'=>$logo,'trajets'=>$routes,
            'conditions'=>SalesRules::current($id)]])->header('Cache-Control','private, no-store');
    }

    public function favorites(Request $r)
    {
        $owner=$this->traveller($r)->id;
        if ($r->boolean('liste')) return $this->listing($r,$owner);
        return response()->json(['ids'=>DB::table('agences_favorites')->where('traveller_id',$owner)
            ->orderBy('Idagence')->pluck('Idagence')])->header('Cache-Control','private, no-store');
    }

    public function favorite(Request $r,int $id)
    {
        $owner=$this->traveller($r)->id;
        $r->validate(['favori'=>'required|boolean']);
        $keys=['traveller_id'=>$owner,'Idagence'=>$id];
        if ($r->boolean('favori')) {
            abort_unless($this->agencies()->where('agences.Idagence',$id)->exists(),404);
            DB::table('agences_favorites')->insertOrIgnore($keys+['depuis'=>now()->format('Y-m-d H:i:s.u')]);
        } else {
            DB::table('agences_favorites')->where($keys)->delete();
        }
        return response()->noContent();
    }

    public function departures(Request $r)
    {
        $owner=$this->traveller($r)->id;
        $rows=PublicTripController::published()
            ->join('agences_favorites as fav','fav.Idagence','=','courses.Idagence')
            ->where('fav.traveller_id',$owner)->whereNotNull('courses.publication_le')
            ->where(fn($q)=>$q->whereNull('fav.depuis')->orWhereColumn('courses.publication_le','>','fav.depuis'))
            ->select(['a.nom as agence','courses.Idagence as id','d.ville as depart','f.ville as arrivee',
                'courses.departureTime as date','courses.Idcource as course'])
            ->orderByDesc('courses.publication_le')->orderByDesc('courses.Idcource')->limit(10)->toBase()->get();
        foreach ($rows as $row) $row->date=\Illuminate\Support\Carbon::parse($row->date,'UTC')->toISOString();
        return response()->json(['data'=>$rows])->header('Cache-Control','private, no-store');
    }

    private function completed(int $owner)
    {
        return DB::table('courses as c')->join('agences as a','a.Idagence','=','c.Idagence')
            ->where('c.statut_enum','termine')
            ->whereExists(fn($q)=>$q->from('passagers as p')->whereColumn('p.Idcource','c.Idcource')
                ->whereColumn('p.Idagence','c.Idagence')->where('p.traveller_id',$owner)
                ->whereNull('p.annule_le')->whereNotNull('p.billet')
                ->where(fn($q)=>$q->whereNotNull('p.embarque_le')->orWhereExists(fn($q)=>$q->from('voyageurs as v')
                    ->whereColumn('v.Idpassager','p.Idpassager')->whereNotNull('v.embarque_le'))));
    }

    public function history(Request $r)
    {
        $owner=$this->traveller($r)->id;
        $r->validate(['agence'=>'sometimes|integer|min:1','page'=>'sometimes|integer|min:1']);
        $query=$this->completed($owner);
        $choices=(clone $query)->select('a.Idagence as id','a.nom')->distinct()->orderBy('a.nom')->get();
        if ($r->filled('agence')) $query->where('a.Idagence',$r->integer('agence'));
        $page=$query->leftJoin('avis_agences as avis',fn($j)=>$j->on('avis.Idcource','=','c.Idcource')
            ->where('avis.traveller_id',$owner))
            ->select('c.Idcource as id','c.nomCourse as course','a.nom as agence','c.departureTime as date','avis.note')
            ->orderByDesc('c.departureTime')->orderByDesc('c.Idcource')->paginate(10);
        foreach ($page as $row) $row->date=\Illuminate\Support\Carbon::parse($row->date,'UTC')->toISOString();
        return response()->json(['agences'=>$choices]+$page->toArray())->header('Cache-Control','private, no-store');
    }

    public function review(Request $r,int $id)
    {
        $owner=$this->traveller($r)->id;
        $data=$r->validate(['note'=>'required|integer|between:1,5','commentaire'=>'nullable|string|max:400']);
        $course=$this->completed($owner)->where('c.Idcource',$id)->first(['c.Idagence']);
        abort_unless($course,403,'Voyage terminé et billet contrôlé requis.');
        $saved=DB::table('avis_agences')->insertOrIgnore($data+['traveller_id'=>$owner,'Idcource'=>$id,
            'Idagence'=>$course->Idagence,'created_at'=>now()]);
        abort_unless($saved,409,'Vous avez déjà évalué ce voyage.');
        return response()->noContent();
    }

    public function reviews(Request $r,int $id)
    {
        $user=$r->user();
        abort_unless($user->role_enum==='superAdmin' ||
            ($user->role_enum==='adminAgence' && $user->Idagence==$id),403);
        Agence::findOrFail($id);
        $query=DB::table('avis_agences')->where('Idagence',$id);
        $average=(clone $query)->avg('note');
        $page=$query->orderByDesc('id')->paginate(10,['id','note','commentaire','created_at']);
        return response()->json(['moyenne'=>$average===null?null:round($average,2)]+$page->toArray())
            ->header('Cache-Control','private, no-store');
    }
}
