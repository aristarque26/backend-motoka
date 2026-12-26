<?php

namespace App\Http\Controllers\API;

use App\Models\Course;
use App\Services\Inbox;
use App\Services\Redemption;
use App\Models\Passager;
use App\Models\Traveller;
use App\Services\AllocatesSeats;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class TravellerController
{
    use AllocatesSeats;

    private const PROFILE = ['nom'=>'required|string|max:100','telephone'=>'required|string|regex:/^\+?[0-9][0-9 ]{6,18}$/D'];

    private function actor(Request $request): Traveller
    {
        $actor = $request->user();
        abort_unless($actor instanceof Traveller && $actor->tokenCan('voyageur'), 403);
        return $actor;
    }

    private function session(Traveller $actor)
    {
        return ['token'=>$actor->createToken('voyageur',['voyageur'],now()->addDays(30))->plainTextToken,
            'profil'=>$actor->only('id','nom','telephone','email')];
    }

    public function register(Request $request)
    {
        $request->merge(['email'=>strtolower(trim($request->string('email')))]);
        $data = $request->validate(self::PROFILE + [
            'email'=>'required|email|max:255|unique:travellers,email',
            'password'=>'required|string|min:8|max:72|confirmed',
        ]);
        $data['password'] = Hash::make($data['password']);
        return response()->json($this->session(Traveller::create($data)),201);
    }

    public function login(Request $request)
    {
        $data = $request->validate(['email'=>'required|email|max:255','password'=>'required|string|max:72']);
        $account = Traveller::where('email',strtolower($data['email']))->first();
        abort_unless($account && Hash::check($data['password'],$account->password),422,'E-mail ou mot de passe incorrect.');
        return $this->session($account);
    }

    public function logout(Request $request)
    {
        $this->actor($request)->currentAccessToken()->delete();
        return response()->noContent();
    }

    public function profile(Request $request)
    {
        return $this->actor($request)->only('id','nom','telephone','email');
    }

    public function update(Request $request)
    {
        $this->actor($request)->update($request->validate(self::PROFILE));
        return $this->profile($request);
    }

    public function password(Request $request)
    {
        $actor = $this->actor($request);
        $data = $request->validate([
            'current_password'=>'required|string|max:72',
            'password'=>'required|string|min:8|max:72|confirmed|different:current_password',
        ]);
        DB::transaction(function () use ($actor, $data) {
            $account = Traveller::lockForUpdate()->findOrFail($actor->getKey());
            abort_unless(Hash::check($data['current_password'], $account->password), 422, 'Mot de passe actuel incorrect.');
            abort_if(strlen($data['password']) > 72, 422, 'Mot de passe trop long (72 octets maximum).');
            $account->update(['password'=>Hash::make($data['password'])]);
            $account->tokens()->whereKeyNot($actor->currentAccessToken()->getKey())->delete();
        });
        return response()->noContent();
    }

    public function seatMap(Request $request, int $id)
    {
        $actor=$this->actor($request);
        $trip = PublicTripController::published()->whereKey($id)->firstOrFail();
        Passager::expireDue($id);
        $rules = \App\Services\SalesRules::current($trip->Idagence);
        return ['offres'=>Redemption::options($actor->id,$trip->Idagence,$trip->tarif),
            'conditions'=>$rules,'limite_guichet'=>\App\Services\SalesRules::deadline($trip,$rules)->toISOString(),
            'guichet'=>$trip->origine?->nom, 'adresse'=>$trip->origine?->adresse,
            'capacite'=>$trip->seatLimit(),'plan'=>$trip->vehicule?->plan_sieges,
            'occupes'=>$trip->passagers()->whereNull('annule_le')->without('voyageurs')->get(['sieges'])
                ->flatMap(fn ($p) => $p->sieges ?? [])->values(),
            'tarif_cdf'=>$trip->tarif, 'depart_le'=>$trip->departureTime->toISOString(),
            'depart'=>$trip->depart,'arrivee'=>$trip->arrivee,'agence'=>$trip->agence];
    }

    public function store(Request $request)
    {
        $actor = $this->actor($request);
        $data = $request->validate([
            ...Redemption::RULES,
            'version_conditions'=>'sometimes|integer|min:0','voyage'=>'required|integer|min:1','reference'=>'required|string|max:64|min:8|alpha_dash:ascii',
            'sieges'=>'required|array|list|min:1|max:20','sieges.*'=>'required|integer|min:1|distinct',
            'noms'=>'required|array|list|min:1|max:20','noms.*'=>'required|string|max:100',
            'tarif_cdf'=>'required|numeric|decimal:0,2|min:0',
        ]);
        abort_if(count($data['noms']) !== count($data['sieges']),422,'Indiquez un nom par siège.');
        $numbers = array_map('intval',$data['sieges']);
        return DB::transaction(function () use ($actor,$data,$numbers) {
            $actor = Traveller::lockForUpdate()->findOrFail($actor->id);
            $existing = $actor->bookings()->where('booking_key',$data['reference'])->first();
            if ($existing) {
                abort_if((bool)$existing->avantage!==isset($data['avantage']),409,'Réservation déjà enregistrée avec un autre tarif.');
                if ($existing->avantage) Redemption::checkChoice($existing->avantage,$data['avantage']);
                abort_if($existing->Idcource != $data['voyage'] || $existing->sieges !== $numbers ||
                    $existing->voyageurs->pluck('nom')->all() !== $data['noms'] ||
                    ($existing->avantage['initial']??round($existing->tarif_unitaire*100)) != round($data['tarif_cdf']*100) || $existing->annule_le ||
                    $existing->echeance_le?->lte(now()),409,'Référence déjà utilisée. Consultez Mes voyages.');
                return ['id'=>$existing->getKey(),'echeance_le'=>$existing->echeance_le];
            }
            $course = Course::lockForUpdate()->findOrFail($data['voyage']);
            Passager::expireDue($course->getKey());
            $trip = PublicTripController::published()->whereKey($course->getKey())->first();
            abort_unless($trip && $trip->tarif !== null && $trip->tarif == $data['tarif_cdf'],409,
                'Voyage ou tarif indisponible. Actualisez les départs.');
            abort_if($actor->bookings()->where('Idcource',$course->getKey())->whereNull('annule_le')
                ->whereNull('billet')->exists(),409,'Une réservation est déjà en attente pour ce départ.');
            $rules = \App\Services\SalesRules::current($course->Idagence,true);
            abort_if((int)($data['version_conditions']??0)!==$rules['version'],409,
                'Conditions modifiées. Relisez les règles de l’agence avant de confirmer.');
            $deadline = \App\Services\SalesRules::deadline($trip,$rules);
            abort_unless($deadline->isFuture(),409,'Le délai de réservation en ligne est dépassé. Rendez-vous au guichet.');
            $count = count($numbers);
            $seats = $this->allocate($course,$count,$numbers);
            $row = $actor->bookings()->make([
                'nomPassager'=>$data['noms'][0], 'telephone'=>$actor->telephone, 'nombre_sieges'=>$count,
                'sieges'=>$seats, 'tarif_unitaire'=>$trip->tarif, 'tarif_paye'=>0, 'devise'=>'CDF',
                'Idcource'=>$course->getKey(), 'Idagence'=>$course->Idagence,
                'echeance_le'=>$deadline,
            ]);
            $row->conditions_vente = $rules;
            $row->au_guichet = true;
            $row->booking_key = $data['reference'];
            $row->save();
            if (isset($data['avantage'])) Redemption::apply($row,$data['avantage']);
            $this->assign($row,array_slice($data['noms'],1));
            Inbox::counter($course,$row->getKey(),false,$row->tarif_unitaire==0);
            return response()->json(['id'=>$row->getKey(),'echeance_le'=>$row->echeance_le],201);
        },3);
    }

    public function reward(Request $request,int $id)
    {
        $owner=$this->actor($request)->id;
        $input=$request->isMethod('post')?$request->validate(
            ['avantage'=>'required|array:id,version,net']+Redemption::RULES):null;
        return DB::transaction(function() use ($owner,$id,$input) {
            $actor=Traveller::lockForUpdate()->findOrFail($owner);
            $booking=$actor->bookings()->without('voyageurs')->findOrFail($id);
            $course=Course::lockForUpdate()->findOrFail($booking->Idcource);
            $row=$actor->bookings()->lockForUpdate()->findOrFail($id);
            abort_if($course->statut_enum!=='en_attente' || $course->depart_signale_le ||
                $row->annule_le || $row->billet || !$row->echeance_le?->isFuture() ||
                $row->nombre_sieges!==1 || !$row->au_guichet,409,'Réservation non modifiable.');
            if ($input) {
                $alreadyApplied=(bool)$row->avantage;
                Redemption::apply($row,$input['avantage']);
                if (!$alreadyApplied) Inbox::counter($course,$id,false,$row->tarif_unitaire==0,true);
                return response()->noContent();
            }
            return response()->json(['offres'=>$row->avantage?[]:
                Redemption::options($owner,$row->Idagence,$row->tarif_unitaire)])
                ->header('Cache-Control','private, no-store');
        });
    }

    public function index(Request $request)
    {
        $actor = $this->actor($request);
        $request->validate(['page'=>'integer|min:1']);
        $page = $actor->bookings()->with(['course.origine','course.destination','course.vehicule','agence'])
            ->latest('Idpassager')->paginate(10);
        $present = function ($row) {
            $trip = $row->course;
            $expired = $row->expire_le || (!$row->annule_le && !$row->billet && $row->echeance_le?->lte(now()));
            $state = $expired ? 'expiree' : (($row->annule_le || $trip->statut_enum === 'annulee') ? 'annulee' :
                ($row->billet ? 'confirmee' : 'attente'));
            $valid = $state === 'confirmee' && $trip->statut_enum === 'en_attente';
            return ['id'=>$row->getKey(),'etat'=>$state,'conditions'=>$row->conditions_vente,'au_guichet'=>$row->au_guichet,
                'guichet'=>$trip->origine?->nom,'adresse'=>$trip->origine?->adresse,'agence'=>$row->agence?->nom,
                'depart'=>$trip->origine?->ville,'arrivee'=>$trip->destination?->ville,
                'course'=>$trip->getKey(),'arrivee_le'=>$trip->arrivalTime,'plaque'=>$trip->vehicule?->immatriculation,
                'depart_le'=>$trip->departureTime,'echeance_le'=>$state==='attente' ? $row->echeance_le : null,
                'avantage'=>$row->avantage,'tarif_cdf'=>$row->tarif_unitaire,'paye_cdf'=>$row->tarif_paye,
                'voyageurs'=>$row->voyageurs->map(fn ($v)=>[
                    'id'=>$v->getKey(),'paye_centimes'=>(int)$v->paye_centimes,'nom'=>$v->nom,'siege'=>$v->siege,'embarque'=>!!$v->embarque_le,
                    'billet'=>$valid && !$v->embarque_le ? $v->billet : null,
                ])];
        };
        $page->through($present);
        $wallet = $request->boolean('wallet') ? $actor->bookings()
            ->whereNotNull('billet')->whereNull('annule_le')->whereNull('expire_le')
            ->whereHas('course', fn ($q) => $q->where('statut_enum','en_attente')->where('departureTime','>',now()))
            ->whereHas('voyageurs', fn ($q) => $q->whereNotNull('billet')->whereNull('embarque_le'))
            ->with(['course.origine','course.destination','course.vehicule','agence','voyageurs'])
            ->get()->sortBy('course.departureTime')->map($present)->values() : null;
        $pending = $request->boolean('wallet') ? $actor->bookings()->without('voyageurs')
            ->whereNull('annule_le')->whereNull('expire_le')->whereNull('billet')
            ->where('echeance_le','>',now())
            ->whereHas('course', fn ($q) => $q->where('statut_enum','en_attente')->where('departureTime','>',now()))
            ->with(['course.origine','course.destination'])->orderBy('echeance_le')->get()
            ->map(fn ($row) => ['id'=>$row->getKey(),'depart'=>$row->course->origine?->ville,
                'arrivee'=>$row->course->destination?->ville,'depart_le'=>$row->course->departureTime,
                'gratuit'=>$row->tarif_unitaire==0,'echeance_le'=>$row->echeance_le]) : null;
        return ['pending'=>$pending,'wallet'=>$wallet,'data'=>$page->items(),'current_page'=>$page->currentPage(),'last_page'=>$page->lastPage()];
    }

    public function ticket(Request $request, int $id, int $person)
    {
        $booking = $this->actor($request)->bookings()->findOrFail($id);
        $passenger = $booking->voyageurs->firstWhere('id', $person);
        abort_unless($passenger, 404);
        abort_if($booking->course->statut_enum !== 'en_attente' || $passenger->embarque_le, 409,
            'Ce billet n’est plus disponible pour l’embarquement.');
        return app(\App\Services\DocumentRenderer::class)->ticket($booking, $passenger);
    }

    public function cancel(Request $request, int $id)
    {
        $actor = $this->actor($request);
        return DB::transaction(function () use ($actor,$id) {
            $row = $actor->bookings()->findOrFail($id);
            $trip = Course::lockForUpdate()->findOrFail($row->Idcource);
            $row = $actor->bookings()->lockForUpdate()->findOrFail($id);
            abort_if($row->annule_le || $row->billet || $row->tarif_paye > 0 || $trip->statut_enum !== 'en_attente'
                || $row->echeance_le?->lte(now()),409,'Cette réservation ne peut plus être annulée ici.');
            \App\Services\SalesRules::check($trip,$row->conditions_vente,'annulation');
            $row->annule_le = now();
            $row->echeance_le = null;
            $row->save();
            if ($row->au_guichet) Inbox::counter($trip,$id,true);
            return response()->noContent();
        });
    }
}
