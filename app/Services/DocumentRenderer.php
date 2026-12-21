<?php

namespace App\Services;

use App\Models\Agence;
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

    public function render(string $format, string $type, ?Agence $agency, array $data)
    {
        $path = $agency ? Storage::disk('local')->path('document-logos/'.$agency->getKey().'.png') : null;
        $data['logo'] = $path && is_file($path) ? $path : null;
        $data['company'] = $agency?->nom ?? 'Motoka';
        $data['contact'] = implode(' · ', array_filter([$agency?->adresse,$agency?->telephone,$agency?->email]));
        $data['color'] = preg_match('/^#[0-9a-f]{6}$/i',$agency?->couleur_primaire ?? '') ? $agency->couleur_primaire : '#13485D';
        $data['stamp'] = 'Motoka · '.now('Africa/Lubumbashi')->format('d/m/Y H:i').' · Lubumbashi';
        if ($format === 'pdf') {
            $data['image'] = $data['qr'] ? $this->qr($data['qr']) : null;
            $pdf = Pdf::setOption(['isRemoteEnabled'=>false,'isPhpEnabled'=>false,'isJavascriptEnabled'=>false])
                ->loadView('transport-document',$data)->setPaper('a4');
            $bytes = $pdf->output();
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
