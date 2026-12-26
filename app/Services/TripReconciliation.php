<?php

namespace App\Services;

use App\Models\Course;

final class TripReconciliation
{
    private function cents($amount): int
    {
        return (int)round($amount * 100);
    }

    public function report(Course $trip, bool $lock = false): array
    {
        $tickets = $lock ? $trip->passagers()->without('voyageurs')->lockForUpdate()->get() : $trip->passagers;
        $parcels = $lock ? $trip->colis()->lockForUpdate()->get() : $trip->colis;
        $totals = [];
        $empty = ['billets'=>0,'colis'=>0,'directs'=>0,'sieges'=>0,'envois'=>0,
            'paye_billets'=>0,'paye_colis'=>0,'reprise'=>0,'inconnu'=>0,'a_verifier'=>0,
            'du_billets'=>0,'du_colis'=>0];
        $pending = 0;
        $tracked = false;
        foreach ($tickets as $ticket) {
            if ($ticket->annule_le || $ticket->expire_le) continue;
            $currency = $ticket->devise ?: 'CDF';
            if ($ticket->tarif_unitaire === null) {
                $totals[$currency] ??= $empty;
                $totals[$currency]['directs'] += $this->cents($ticket->tarif_paye);
                continue;
            }
            if (!$ticket->billet) {
                $pending += $ticket->nombre_sieges;
                continue;
            }
            $tracked = true;
            $totals[$currency] ??= $empty;
            $price = $this->cents($ticket->tarif_unitaire) * $ticket->nombre_sieges;
            $paid = $this->cents($ticket->tarif_paye);
            $totals[$currency]['sieges'] += $ticket->nombre_sieges;
            $totals[$currency]['billets'] += $price;
            if (!empty($ticket->avantage)) {
                $remise=(int)($ticket->avantage['remise']??0);
                $totals[$currency]['remises']=($totals[$currency]['remises']??0)+$remise;
                if (!$price) $totals[$currency]['valeur_offerts']=($totals[$currency]['valeur_offerts']??0)+$remise;
            }
            $totals[$currency]['paye_billets'] += $paid;
            $totals[$currency]['du_billets'] += max(0,$price-$paid);
        }
        foreach ($parcels as $parcel) {
            $currency = $parcel->devise ?: 'CDF';
            $totals[$currency] ??= $empty;
            $totals[$currency]['envois']++;
            $price = $this->cents($parcel->prix);
            $totals[$currency]['colis'] += $price;
            if (!$parcel->payeur || $parcel->prix === null) {
                $totals[$currency]['inconnu'] += $price;
                $totals[$currency]['a_verifier']++;
                continue;
            }
            $tracked = true;
            $totals[$currency]['paye_colis'] += $parcel->paye_centimes;
            $totals[$currency]['reprise'] += (int)($parcel->reprise_paiement['centimes'] ?? 0);
            $totals[$currency]['du_colis'] += max(0,$price-$parcel->paye_centimes);
        }
        ksort($totals);
        $unknown = 0;
        foreach ($totals as &$row) {
            $row['attendu'] = $row['billets'] + $row['colis'] + $row['directs'];
            $row['paye'] = $row['paye_billets'] + $row['paye_colis'] + $row['directs'];
            $row['reste'] = $row['du_billets'] + $row['du_colis'];
            $unknown += $row['a_verifier'];
        }
        unset($row);
        $price = $this->cents($trip->PrixReel);
        $delta = isset($totals['CDF']) ? $price - $totals['CDF']['attendu'] : null;
        $report = ['course'=>$trip->getKey(),'devises'=>(object)$totals,'en_attente'=>$pending,
            'prix_cdf'=>$price,'agence_cdf'=>$this->cents($trip->montant_agence),
            'chauffeur_cdf'=>$this->cents($trip->montant_chauffeur),'ecart_cdf'=>$delta,
            'ventilation'=>$tracked,'justifier'=>!!$delta || isset($totals['USD']) || $unknown > 0];
        $report['version'] = hash('sha256',json_encode($report, JSON_THROW_ON_ERROR));
        return $report;
    }
}
