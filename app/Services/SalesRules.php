<?php
namespace App\Services;

use App\Models\Agence;
use App\Models\Course;

final class SalesRules
{
    public const DEFAULTS = ['version'=>0,'reservation'=>null,'acompte'=>100,'embarquement'=>null,
        'annulation'=>null,'modification'=>null,'poids_colis'=>null,'bagages'=>'','colis'=>'','report'=>''];

    public static function current(int $agency,bool $lock=false): array
    {
        $row = Agence::when($lock,fn ($q)=>$q->lockForUpdate())->findOrFail($agency,['Idagence','conditions_vente']);
        return ($row->conditions_vente ?? []) + self::DEFAULTS;
    }

    public static function deadline(Course $trip,array $rules)
    {
        $deadline = $trip->counterDeadline();
        if ($rules['reservation']) $deadline = $deadline->min(now()->addMinutes($rules['reservation']));
        if ($rules['embarquement']!==null) {
            $deadline = $deadline->min($trip->departureTime->copy()->subMinutes($rules['embarquement']));
        }
        return $deadline;
    }

    public static function check(Course $trip,?array $rules,string $key): void
    {
        $minutes = $rules[$key] ?? null;
        if ($minutes===null) return;
        $limit = $trip->departureTime?->copy()->subMinutes($minutes);
        abort_if(!$limit || now()->gte($limit) || $trip->depart_confirme_le || $trip->depart_signale_le,409,
            'Délai dépassé pour cette opération selon les conditions de la réservation.');
    }

    public static function parcel(array $rules,$kg): void
    {
        $max = $rules['poids_colis'];
        abort_if($max!==null && $kg>$max,422,"Poids maximal autorisé par colis : $max kg.");
    }
}
