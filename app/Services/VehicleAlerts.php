<?php

namespace App\Services;

use App\Models\Vehicule;

class VehicleAlerts
{
    public static function items(Vehicule $vehicule): array
    {
        $alerts = $vehicule->alertesMaintenance->sortByDesc('IdAlertemaintenance')->values()->toArray();
        // Calcul à la lecture pour que tout nouveau relevé ou entretien actualise les rappels.
        $latest = $vehicule->maintenances->sortByDesc('IdMaintenance')->sortByDesc('Date_maintenance')->unique('Type_Enum');
        foreach ($latest as $entry) {
            if (!$entry->prochain_km) {
                continue;
            }
            $remaining = round($entry->prochain_km - $vehicule->kilometrage - $vehicule->km_estimes, 2);
            if ($remaining <= 500) {
                $alerts[] = [
                    'IdAlertemaintenance' => -$entry->IdMaintenance, 'Idvehicule' => $vehicule->getKey(),
                    'type_alerte' => $entry->Type_Enum, 'seuil_valeur' => $entry->prochain_km,
                    'message' => $remaining > 0 ? "Entretien dans $remaining km" : 'Entretien à effectuer',
                    'date_alerte' => null, 'phase' => $remaining > 0 ? 'proche' : 'atteint',
                ];
            }
        }

        foreach (['Date_Expir_Assurance'=>'Assurance', 'visiteTech'=>'Visite technique'] as $field => $label) {
            $date = $vehicule->$field?->toDateString();
            if ($date && $date > today()->addDays(30)->toDateString()) {
                continue;
            }
            $expired = $date && $date < today()->toDateString();
            $alerts[] = [
                'IdAlertemaintenance'=>$field, 'Idvehicule'=>$vehicule->getKey(),
                'type_alerte'=>$label, 'date_alerte'=>null, 'seuil_valeur'=>null,
                'message'=>!$date ? 'Document absent' : ($expired ? 'Document expiré le ' : 'À renouveler avant le ').$date,
                'phase'=>($expired ? 'expire' : 'proche').$date,
            ];
        }
        return $alerts;
    }

    public static function scan(): void
    {
        Vehicule::with(['maintenances', 'alertesMaintenance'])->chunkById(100, function ($vehicles) {
            foreach ($vehicles as $vehicle) {
                foreach (self::items($vehicle) as $item) {
                    Inbox::vehicle($vehicle, $item);
                }
            }
        }, 'Idvehicule');
    }
}
