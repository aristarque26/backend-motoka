<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Agence;
use App\Services\DocumentRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CommercialDocumentController extends Controller
{
    private const LIMITS = ['entete'=>52,'coordonnees'=>100,'mention'=>90,'merci'=>54,'pied'=>64,
        'billet'=>80,'recu'=>80,'colis'=>80];

    private function agency(Request $r,int $id,bool $lock=false): Agence
    {
        $user = $r->user();
        abort_unless($user->role_enum==='superAdmin' ||
            ($user->role_enum==='adminAgence' && $user->Idagence==$id),403);
        return Agence::when($lock,fn ($q)=>$q->lockForUpdate())->findOrFail($id);
    }

    private function payload(Agence $agency): array
    {
        $settings = $agency->documents_commerciaux ?? [];
        return ['data'=>['nom'=>$agency->nom,'version'=>$settings['version']??0,
            'contact'=>implode(' · ',array_filter([$agency->adresse,$agency->telephone,$agency->email])),
            'textes'=>($settings['textes']??[])+array_fill_keys(array_keys(self::LIMITS),''),
            'limites'=>self::LIMITS]];
    }

    private function texts(Request $r): array
    {
        $keys = implode(',',array_keys(self::LIMITS));
        $rules = ['textes'=>"required|array:$keys|required_array_keys:$keys"];
        foreach (self::LIMITS as $key=>$length) {
            $rules["textes.$key"] = ['nullable','string',"max:$length",'not_regex:/[\x00-\x1F\x7F]/u'];
        }
        return array_map(fn ($s)=>trim($s??''),$r->validate($rules)['textes']);
    }

    public function index(Request $r,int $id)
    {
        return $this->payload($this->agency($r,$id));
    }

    public function save(Request $r,int $id)
    {
        return DB::transaction(function () use ($r,$id) {
            $agency = $this->agency($r,$id,true);
            $r->validate(['version'=>'required|integer|min:0']);
            $version = $agency->documents_commerciaux['version']??0;
            abort_if($r->integer('version')!==$version,409,'Les textes ont changé. Rechargez la version publiée.');
            $agency->documents_commerciaux = ['version'=>$version+1,'textes'=>$this->texts($r)];
            $agency->save();
            return $this->payload($agency);
        });
    }

    public function preview(Request $r,int $id,DocumentRenderer $renderer)
    {
        $agency = $this->agency($r,$id);
        $r->validate(['type'=>'required|in:billet,recu,recu-colis,colis']);
        $agency->documents_commerciaux = ['textes'=>$this->texts($r)];
        $data = ['specimen'=>true,'qr'=>null,'notes'=>[],'subtitle'=>'Beni · Guichet de démonstration'];
        if ($r->type==='billet') {
            $data += ['name'=>'Voyageur de démonstration','seat'=>'A3','tripId'=>'EX','bookingId'=>'EX',
                'from'=>'Beni','to'=>'Butembo','stop'=>'Agence de Beni · Avenue principale',
                'departure'=>'15/01/2027 · 08:00','arrival'=>'15/01/2027 · 10:00','plate'=>'EXEMPLE',
                'status'=>'Non valable','reference'=>'SPECIMEN','price'=>'25 000 CDF','paid'=>'25 000 CDF',
                'payment'=>'Soldé','groupTotal'=>'50 000 CDF','groupPaid'=>'25 000 CDF'];
        } elseif ($r->type==='colis') {
            $data += ['title'=>'Bordereau de colis','headers'=>['Rubrique','Détail'],
                'rows'=>[['Expéditeur','Client exemple'],['Destinataire','Destinataire exemple'],
                    ['Description','Carton'],['Poids','2 kg'],['Prix','5 000 CDF'],['Statut','Enregistré'],
                    ['Course #EX','Beni → Butembo']]];
        } elseif ($r->type==='recu-colis') {
            $data += ['title'=>'Reçu de paiement du colis','headers'=>['Rubrique','Détail'],
                'rows'=>[['Guichet','Beni'],['Tarif','5 000 CDF'],['Montant du mouvement','3 000 CDF'],
                    ['Reste dû après opération','2 000 CDF'],['Mode','Espèces']]];
        } else {
            $data += ['title'=>'Reçu de paiement','headers'=>['Siège','Montant CDF','Solde après opération CDF'],
                'rows'=>[['A3',25000,0]]];
            $data['notes'][] = 'Total · 25 000 CDF · Espèces';
        }
        return $renderer->render('pdf',$r->type,$agency,$data);
    }
}
