<?php

namespace App\Services;

use App\Models\Course;
use App\Models\Passager;

trait AllocatesSeats
{
    private function seats(Course $course, int $count, ?int $except = null): void
    {
        if ($course->Idvehicule) {
            $course->setRelation('vehicule', $course->vehicule()->lockForUpdate()->firstOrFail());
        }
        $limit = $course->seatLimit();
        abort_unless($limit, 422, 'Affectez un véhicule ou précisez la capacité de la course.');
        $occupied = $course->passagers()->whereNull('annule_le')
            ->when($except, fn ($q) => $q->where('Idpassager', '!=', $except))->sum('nombre_sieges');
        abort_if($occupied + $count + count($course->vehicule?->plan_sieges['bloques'] ?? []) > $limit, 409, 'Places restantes insuffisantes.');
    }

    private function allocate(Course $course, int $count, ?array $requested, ?int $except = null): array
    {
        $this->seats($course, $count, $except);
        $limit = $course->seatLimit();
        $taken = $course->passagers()->whereNull('annule_le')
            ->when($except, fn ($q) => $q->where('Idpassager', '!=', $except))
            ->get(['sieges'])->flatMap(fn ($p) => $p->sieges ?? [])->all();
        $taken = array_merge($taken, $course->vehicule?->plan_sieges['bloques'] ?? []);
        if ($requested === null) {
            return array_slice(array_values(array_diff(range(1, $limit), $taken)), 0, $count);
        }
        $numbers = array_map('intval', $requested);
        abort_if(count($numbers) !== $count || count(array_unique($numbers)) !== $count || max($numbers) > $limit,
            422, 'Choisissez un numéro valide et distinct par place.');
        abort_if(array_intersect($numbers, $taken), 409, 'Un siège sélectionné est réservé ou bloqué.');
        return $numbers;
    }

    private function assign(Passager $row, array $names): void
    {
        $row->voyageurs()->delete();
        foreach ([$row->nomPassager, ...$names] as $i => $name) {
            $row->voyageurs()->create(['nom' => $name, 'siege' => $row->sieges[$i]]);
        }
        $row->unsetRelation('voyageurs');
    }
}
