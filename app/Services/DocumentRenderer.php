<?php

namespace App\Services;

use App\Models\Agence;
use App\Models\Passager;
use App\Models\Voyageur;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class DocumentRenderer
{
    private function qr(string $value): string
    {
        $matrix = Encoder::encode($value, ErrorCorrectionLevel::M())->getMatrix();
        $size = ($matrix->getWidth()+8)*10;
        $image = imagecreatetruecolor($size,$size);
        imagefill($image,0,0,0xffffff);
        for ($y=0; $y<$matrix->getHeight(); $y++) {
            for ($x=0; $x<$matrix->getWidth(); $x++) {
                if ($matrix->get($x,$y)) imagefilledrectangle($image,40+$x*10,40+$y*10,49+$x*10,49+$y*10,0);
            }
        }
        ob_start();
        imagepng($image);
        return 'data:image/png;base64,'.base64_encode(ob_get_clean());
    }

    public function ticket(Passager $booking, Voyageur $person)
    {
        $trip = $booking->course;
        abort_if(!$trip || $trip->statut_enum === 'annulee' || $booking->annule_le ||
            $person->Idpassager != $booking->getKey() || !$person->nom || !$person->billet, 409, 'Billet indisponible.');
        $active = !$person->embarque_le && $trip->statut_enum === 'en_attente';
        $unit = $booking->tarif_unitaire;
        $due = $unit === null ? null : max(0, (int)round($unit * 100) - (int)$person->paye_centimes);
        $fmt = fn ($value) => $value?->copy()->setTimezone('Africa/Lubumbashi')->format('d/m/Y · H:i') ?? 'À confirmer';
        $money = fn ($amount) => number_format($amount, 2, ',', ' ').' '.$booking->devise;
        return $this->render('pdf','billet', $booking->agence, [
            'qr'=>$active ? $person->billet : null, 'reference'=>$person->billet,
            'status'=>$active ? 'À contrôler' : ($person->embarque_le ? 'Déjà contrôlé' : 'Voyage clôturé'),
            'name'=>$person->nom, 'seat'=>$person->siege, 'tripId'=>$trip->getKey(), 'bookingId'=>$booking->getKey(),
            'from'=>$trip->origine?->ville ?: $trip->AdresseDepart,
            'to'=>$trip->destination?->ville ?: $trip->AdresseArrive,
            'stop'=>implode(' · ', array_unique(array_filter([$trip->origine?->nom, $trip->origine?->adresse, $trip->AdresseDepart]))) ?: 'À confirmer',
            'paid'=>$money((int)$person->paye_centimes / 100),
            'groupTotal'=>$unit !== null && $booking->nombre_sieges > 1 ? $money($unit * $booking->nombre_sieges) : null,
            'groupPaid'=>$money($booking->tarif_paye),
            'departure'=>$fmt($trip->departureTime), 'arrival'=>$fmt($trip->arrivalTime),
            'plate'=>$trip->vehicule?->immatriculation ?? 'À confirmer',
            'price'=>$unit === null ? 'Voir réservation' : $money($unit),
            'payment'=>$due === null ? 'À vérifier' : ($due ? 'Reste dû · '.$money($due / 100) : 'Soldé'),
        ]);
    }

    public function render(string $format, string $type, ?Agence $agency, array $data)
    {
        $path = $agency ? Storage::disk('local')->path('document-logos/'.$agency->getKey().'.png') : null;
        $data['logo'] = $path && is_file($path) ? $path : null;
        $data['company'] = $agency?->nom ?? 'Motoka';
        $data['contact'] = implode(' · ', array_filter([$agency?->adresse,$agency?->telephone,$agency?->email]));
        $data['color'] = preg_match('/^#[0-9a-f]{6}$/i',$agency?->couleur_primaire ?? '') ? $agency->couleur_primaire : '#13485D';
        $commercial = in_array($type,['billet','recu','recu-colis','colis'],true);
        $custom = $commercial ? ($agency?->documents_commerciaux['textes'] ?? []) : [];
        $data['commercialDocument'] = $commercial;
        $data['custom'] = $custom;
        $data['specific'] = $custom[$type==='recu-colis'?'recu':$type] ?? '';
        $data['specimen'] = $data['specimen'] ?? false;
        if (!empty($custom['coordonnees'])) $data['contact'] = $custom['coordonnees'];
        // Choose legible text over the agency's original color.
        $rgb = array_map(fn ($hex)=>hexdec($hex)/255,str_split(substr($data['color'],1),2));
        [$red,$green,$blue] = array_map(fn ($v)=>$v<=0.04045 ? $v/12.92 : (($v+0.055)/1.055)**2.4,$rgb);
        $data['ink'] = 0.2126*$red+0.7152*$green+0.0722*$blue > 0.179 ? '#000000' : '#ffffff';
        $data['stamp'] = 'Motoka · '.now('Africa/Lubumbashi')->format('d/m/Y H:i').' · Lubumbashi';
        if ($format === 'pdf') {
            $data['image'] = $data['qr'] ? $this->qr($data['qr']) : null;
            $make = fn (bool $compact)=>Pdf::setOption(['isRemoteEnabled'=>false,'isPhpEnabled'=>false,'isJavascriptEnabled'=>false])
                ->loadView($type === 'billet' ? 'travel-ticket' : 'transport-document',$data + ['compactTicket'=>$compact])
                ->setPaper($type === 'billet' ? 'a5' : 'a4');
            $pdf = $make(false);
            $bytes = $pdf->output();
            if ($type === 'billet' && $pdf->getDomPDF()->getCanvas()->get_page_count()>1) {
                $bytes = $make(true)->output();
            }
            $mime = 'application/pdf';
        } else {
            $bytes = $this->excel($data);
            $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        }
        return response($bytes,200,['Content-Type'=>$mime,'Content-Disposition'=>'attachment; filename="motoka-'.$type.'.'.$format.'"',
            'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }

    private function excel(array $d): string
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $end = chr(64+count($d['headers']));
        foreach ([$d['company'],$d['contact'],$d['title'],$d['subtitle']] as $i=>$line) {
            $n = $i+1;
            $sheet->mergeCells("A$n:$end$n");
            $sheet->setCellValueExplicit("A$n",$line,DataType::TYPE_STRING);
            $sheet->getRowDimension($n)->setRowHeight(25);
        }
        if ($d['logo']) {
            $logo = new Drawing();
            $logo->setPath($d['logo'])->setCoordinates(chr(ord($end)+1).'1')->setHeight(52)->setWorksheet($sheet);
        }
        $sheet->getStyle('A1:A4')->getFont()->setBold(true)->getColor()->setRGB(substr($d['color'],1));
        foreach ([$d['headers'], ...$d['rows']] as $i=>$values) {
            foreach ($values as $j=>$value) {
                $cell = chr(65+$j).($i+6);
                if (is_float($value) || is_int($value)) {
                    $sheet->setCellValueExplicit($cell,$value,DataType::TYPE_NUMERIC);
                    if ($j !== 0) $sheet->getStyle($cell)->getNumberFormat()->setFormatCode('#,##0.00');
                } else {
                    $sheet->setCellValueExplicit($cell,(string)$value,DataType::TYPE_STRING);
                }
            }
        }
        foreach (range('A',$end) as $col) $sheet->getColumnDimension($col)->setWidth($col==='A' ? 39 : 26);
        $sheet->getStyle("A6:{$end}6")->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle("A6:{$end}6")->getFill()->setFillType('solid')->getStartColor()->setRGB('13485D');
        $sheet->freezePane('A7');
        $n = count($d['rows'])+8;
        foreach ([...$d['notes'],$d['stamp']] as $line) {
            $sheet->mergeCells("A$n:$end$n");
            $sheet->setCellValueExplicit("A$n",$line,DataType::TYPE_STRING);
            $n++;
        }
        $sheet->getStyle("A1:$end$n")->getAlignment()->setWrapText(true);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);
        ob_start();
        try {
            (new Xlsx($book))->save('php://output');
            return ob_get_contents();
        } finally {
            ob_end_clean();
            $book->disconnectWorksheets();
        }
    }
}
