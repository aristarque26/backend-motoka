<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Agence;
use App\Models\ReglementBillet;
use App\Models\Succursale;
use App\Services\DocumentRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

class DocumentController extends Controller
{
    private const ZONE = 'Africa/Lubumbashi';

    private function identityData(Agence $agency): array
    {
        $id = $agency->getKey();
        $path = "document-logos/$id.png";
        $disk = Storage::disk('local');
        $png = $disk->exists($path) ? $disk->get($path) : null;
        $color = preg_match('/^#[0-9a-f]{6}$/iD',$agency->couleur_primaire ?? '')
            ? strtoupper($agency->couleur_primaire) : '#3B82F6';
        return ['Idagence'=>$id,'nom'=>$agency->nom,'couleur_primaire'=>$color,
            'logo'=>$png ? 'data:image/png;base64,'.base64_encode($png) : null,
            'presentation_publique'=>$agency->presentation_publique??'','logo_public'=>(bool)$agency->logo_public,
            'version'=>hash('sha256',$id.'|'.$color.'|'.$png.'|'.$agency->presentation_publique.'|'.(int)$agency->logo_public)];
    }

    public function identity(Request $r,int $id)
    {
        $user = $r->user();
        abort_unless($user->role_enum==='superAdmin' || ($user->Idagence==$id &&
            in_array($user->role_enum,['adminAgence','adminSuccursale','dispatcher','chauffeur'],true)),403);
        return response()->json(['data'=>$this->identityData(Agence::findOrFail($id))])
            ->header('Cache-Control','private, no-store');
    }

    public function saveIdentity(Request $r,int $id)
    {
        $user = $r->user();
        abort_unless($user->role_enum==='superAdmin' ||
            ($user->role_enum==='adminAgence' && $user->Idagence==$id),403);
        $r->validate(['couleur_primaire'=>['required','string','regex:/^#[0-9a-f]{6}$/iD'],
            'version'=>'required|string|size:64','retirer_logo'=>'sometimes|boolean',
            'presentation_publique'=>'sometimes|nullable|string|max:400','logo_public'=>'sometimes|boolean']);
        abort_if($r->boolean('retirer_logo') && $r->hasFile('logo'),422,'Choisissez une seule action pour le logo.');
        return \Illuminate\Support\Facades\DB::transaction(function () use ($r,$id) {
            $agency = Agence::lockForUpdate()->findOrFail($id);
            abort_if($this->identityData($agency)['version'] !== $r->version,409,
                'Identité modifiée depuis un autre appareil. Rechargez avant de réessayer.');
            $agency->couleur_primaire = strtoupper($r->couleur_primaire);
            if ($r->has('presentation_publique')) $agency->presentation_publique=$r->input('presentation_publique');
            if ($r->has('logo_public')) $agency->logo_public=$r->boolean('logo_public');
            if ($r->boolean('retirer_logo') || ($r->hasFile('logo') && !$r->has('logo_public'))) $agency->logo_public=false;
            $agency->save();
            if ($r->hasFile('logo')) $this->storeLogo($r,$id);
            if ($r->boolean('retirer_logo')) {
                $disk = Storage::disk('local');
                $path = "document-logos/$id.png";
                if ($disk->exists($path)) abort_unless($disk->delete($path),500,'Impossible de retirer le logo.');
            }
            return ['data'=>$this->identityData($agency)];
        });
    }

    public function logo(Request $r, int $id)
    {
        $user = $r->user();
        abort_unless($user->role_enum === 'superAdmin' ||
            ($user->role_enum === 'adminAgence' && $user->Idagence == $id), 403);
        \Illuminate\Support\Facades\DB::transaction(function () use ($r,$id) {
            $agency = Agence::lockForUpdate()->findOrFail($id);
            $agency->logo_public=false;
            $agency->save();
            $this->storeLogo($r,$id);
        });
        return response()->noContent();
    }

    private function storeLogo(Request $r,int $id): void
    {
        $r->validate(['logo'=>'required|file|mimes:png,jpg,jpeg|max:2048|dimensions:max_width=2400,max_height=2400']);
        $src = imagecreatefromstring($r->file('logo')->get());
        abort_unless($src, 422, 'Logo illisible.');
        $scale = min(1, 480 / max(imagesx($src), imagesy($src)));
        $image = imagecreatetruecolor(max(1, (int)(imagesx($src)*$scale)), max(1, (int)(imagesy($src)*$scale)));
        imagefill($image,0,0,0xffffff);
        imagecopyresampled($image,$src,0,0,0,0,imagesx($image),imagesy($image),imagesx($src),imagesy($src));
        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        abort_unless(Storage::disk('local')->put("document-logos/$id.png", $png), 500);
    }

    private function date($value): string
    {
        return $value ? Carbon::parse($value)->setTimezone(self::ZONE)->format('d/m/Y H:i') : 'À confirmer';
    }

    public function download(Request $r, string $type, ?int $id = null)
    {
        $r->validate(['format'=>'sometimes|in:pdf,xlsx']);
        $format = $r->input('format','pdf');
        abort_if($format === 'xlsx' && !in_array($type,['manifeste','caisse','finances']), 422);
        $bookings = app(PassagerController::class);
        $agency = null;
        $qr = null;
        $rows = [];
        $notes = [];
        $headers = ['Détail', 'Information'];
        switch ($type) {
            case 'billet':
            case 'manifeste':
                $trip = $bookings->courses($r)->with('passagers')->findOrFail($id);
                $agency = $trip->Idagence;
                $subtitle = "Course #$id · ".$trip->nomCourse;
                $route = $trip->AdresseDepart.' → '.$trip->AdresseArrive;
                $people = $trip->passagers->whereNull('annule_le')->flatMap(fn ($p) => $p->voyageurs);
                if ($type === 'billet') {
                    $r->validate(['voyageur'=>'required|integer|min:1']);
                    $person = $people->firstWhere('id', $r->integer('voyageur'));
                    abort_unless($person && $person->billet && $person->nom && $trip->statut_enum !== 'annulee', 409, 'Billet indisponible.');
                    $booking = $trip->passagers->firstWhere('Idpassager',$person->Idpassager);
                    return app(DocumentRenderer::class)->ticket($booking, $person);
                } else {
                    $title = 'Manifeste des passagers';
                    $subtitle .= ' · '.$route.' · '.$this->date($trip->departureTime);
                    $headers = ['Siège','Voyageur','Réservation','Embarquement'];
                    $present = 0;
                    foreach ($people->sortBy('siege') as $p) {
                        if ($p->embarque_le) $present++;
                        $rows[] = [$p->siege,$p->nom ?? 'À compléter','#'.$p->Idpassager,
                            $p->embarque_le ? $this->date($p->embarque_le) : 'Sans contrôle'];
                    }
                    $notes[] = $people->count().' voyageurs · '.$present.' embarqués · '.($people->count()-$present).' sans contrôle';
                }
                break;
            case 'recu':
                $payment = ReglementBillet::whereIn('Idpassager', $bookings->visible($r)->select('Idpassager'))->findOrFail($id);
                $booking = $bookings->visible($r)->findOrFail($payment->Idpassager);
                $agency = $booking->Idagence;
                $title = 'Reçu de '.$payment->nature.' #'.$id;
                $subtitle = 'Course #'.$booking->Idcource.' · Réservation #'.$booking->Idpassager.' · '.$this->date($payment->created_at);
                $headers = ['Siège','Montant CDF','Solde après opération CDF'];
                foreach ($payment->repartition as $part) {
                    $rows[] = [$part['siege'],$part['centimes']/100,$part['solde_centimes']/100];
                }
                $notes[] = 'Réservation au nom de '.$booking->nomPassager;
                $notes[] = 'Total · '.number_format($payment->centimes/100,2,',',' ').' CDF · '.str_replace('_',' ',$payment->mode).' · Agent #'.$payment->agent_id;
                if ($payment->motif) $notes[] = 'Motif · '.$payment->motif;
                break;
            case 'recu-colis':
                $payment = \Illuminate\Support\Facades\DB::table('reglements_colis')->find($id);
                abort_unless($payment && $id,404);
                $parcel = app(ColisController::class)->show($r,$payment->Idcolis)['data'];
                $agency = $parcel->Idagence;
                $title = $payment->nature === 'paiement' ? 'Reçu de paiement du colis' : 'Reçu de remboursement du colis';
                $subtitle = $parcel->CodeColis.' · Reçu #'.$id;
                $money = fn ($amount) => number_format($amount/100,2,',',' ').' '.$payment->devise;
                $rows = [
                    ['Guichet',Succursale::findOrFail($payment->Idsuccursale)->nom],
                    ['Date (Lubumbashi)',Carbon::parse($payment->created_at)->setTimezone(self::ZONE)->format('d/m/Y H:i')],
                    ['Tarif',$money(round($parcel->prix*100))],['Montant du mouvement',$money($payment->centimes)],
                    ['Reste dû après opération',$money($payment->solde_centimes)],
                    ['Mode',str_replace('_',' ',$payment->mode)],['Agent','#'.$payment->agent_id],
                ];
                if ($payment->motif) $notes[] = 'Motif · '.$payment->motif;
                break;
            case 'colis':
                $parcel = app(ColisController::class)->show($r,$id)['data'];
                $agency = $parcel->Idagence;
                $title = 'Bordereau de transport';
                $subtitle = 'Colis '.$parcel->CodeColis;
                $qr = $parcel->CodeColis;
                if ($parcel->destination) $notes[] = 'Destination · '.$parcel->destination->nom.' · '.$parcel->destination->ville;
                $status = match ($parcel->statut_enum) {
                    'enregistre' => 'En attente d’envoi',
                    'en_transit' => $parcel->recu_le ? 'Reçu à destination' : 'En transit',
                    'livre' => 'Code validé',
                    'recupere' => 'Retiré',
                    default => 'À vérifier',
                };
                $rows = [['Expéditeur',$parcel->nomExpediteur],['Téléphone',$parcel->TelephoneExpedit],
                    ['Destinataire',$parcel->nomDestinateur],['Téléphone',$parcel->telephone_destinataire],
                    ['Description',$parcel->Description],['Poids',$parcel->Poids.' kg'],
                    ['Prix',$parcel->prix.' '.$parcel->devise],['Statut',$status]];
                foreach ($parcel->courses as $trip) {
                    $rows[] = ['Course #'.$trip->Idcource,$trip->AdresseDepart.' → '.$trip->AdresseArrive];
                }
                foreach (['recu_le'=>'Reçu à destination', 'livre_le'=>'Code validé', 'recupere_le'=>'Retrait confirmé'] as $field => $label) {
                    if ($parcel->$field) {
                        $rows[] = [$label, $this->date($parcel->$field)];
                    }
                }
                $notes[] = 'Signature au dépôt __________________       Signature au retrait __________________';
                break;
            case 'caisse':
                $r->validate(['Idsuccursale'=>'required|integer']);
                $row = app(CashController::class)->index($r)->getData(true)['data']['succursales'][0];
                $session = $row['session'];
                abort_unless($session && $session['ferme_le'],409,'Clôturez la caisse avant cet export.');
                $agency = Succursale::findOrFail($row['id'])->Idagence;
                $title = 'Clôture de caisse';
                $subtitle = $row['nom'].' · '.$r->jour.' · '.$r->devise;
                $headers = ['Libellé','Montant '.$r->devise];
                foreach (['fond'=>'Fond initial','billets'=>'Billets encaissés','rembourses'=>'Remboursements',
                    'autres'=>'Autres entrées','depenses'=>'Dépenses','especes'=>'Mouvement net en espèces',
                    'theorique'=>'Espèces attendues','compte'=>'Espèces comptées','ecart'=>'Écart',
                    'colis'=>'Colis encaissés','colis_rembourses'=>'Colis remboursés',
                    'avance'=>'Avances chauffeurs','versement'=>'Versements chauffeurs','restitution'=>'Restitutions chauffeurs',
                    'envoyes'=>'Transferts envoyés','recus'=>'Transferts reçus','retours'=>'Fonds retournés'] as $key=>$label) {
                    $rows[] = [$label, ($row[$key] ?? $session[$key])/100];
                }
                foreach ($row['modes'] as $mode=>$amount) $rows[] = ['Net · '.str_replace('_',' ',$mode),$amount/100];
                foreach ($row['agents'] as $agent) $rows[] = ['Net · '.$agent['nom'],($agent['entrees']-$agent['sorties'])/100];
                $notes[] = 'Ouverture #'.$session['ouvert_par'].' · '.$this->date($session['ouvert_le']).' | Clôture #'.$session['ferme_par'].' · '.$this->date($session['ferme_le']);
                if ($session['motif']) $notes[] = 'Justification · '.$session['motif'];
                break;
            case 'finances':
                $data = app(TransactionFinanceController::class)->rapport($r)['data'];
                $agency = $r->user()->role_enum === 'superAdmin' ? $r->integer('Idagence') : $r->user()->Idagence;
                $title = 'Rapport financier';
                $subtitle = $r->date ?? (($r->du ?? 'Début').' → '.($r->au ?? 'Aujourd’hui'));
                $branch = $r->user()->role_enum === 'superAdmin' ? $r->Idsuccursale : ($r->user()->Idsuccursale ?: $r->Idsuccursale);
                if ($branch) $subtitle .= ' · Succursale #'.$branch;
                $headers = ['Agence','Devise','Recettes','Dépenses','Solde'];
                foreach ($data as $currency=>$total) {
                    foreach ($total['agences'] as $group) {
                        $rows[] = [$group['nom'],$currency,$group['recettes'],$group['depenses'],$group['solde']];
                    }
                    $rows[] = ['Total',$currency,$total['recettes'],$total['depenses'],$total['solde']];
                    foreach ($total['categories'] as $kind=>$values) {
                        foreach ($values as $category=>$amount) {
                            $notes[] = ucfirst($kind).' · '.str_replace('_',' ',$category).' · '.number_format($amount,2,',',' ').' '.$currency;
                        }
                    }
                    $notes[] = 'Commissions incluses · '.number_format($total['commissions'],2,',',' ').' '.$currency;
                }
                if (!$rows) $notes[] = 'Aucune écriture sur la période sélectionnée.';
                break;
            default: abort(404);
        }
        $brand = $agency ? Agence::findOrFail($agency) : null;
        return app(DocumentRenderer::class)->render($format, $type, $brand, compact('title','subtitle','headers','rows','notes','qr'));
    }
}
