<?php

namespace App\Services;

use App\Models\Course;
use Illuminate\Support\Facades\DB;

final class Loyalty
{
    public static function settings(?string $json): array
    {
        return $json ? json_decode($json,true,512,JSON_THROW_ON_ERROR)
            : ['actif'=>false,'points'=>10,'mois'=>12,'version'=>0];
    }

    // Called inside the arrival transaction while the course is locked.
    public static function credit(Course $course): void
    {
        if ($course->statut_enum !== 'termine') return;
        $agency = $course->Idagence;
        $rules = self::settings(DB::table('agences')->where('Idagence',$agency)
            ->sharedLock()->value('programme_fidelite'));
        if (!$rules['actif']) return;

        $owners = DB::table('passagers as p')->join('voyageurs as v','v.Idpassager','=','p.Idpassager')
            ->where('p.Idcource',$course->getKey())->where('p.Idagence',$agency)
            ->whereNotNull('p.traveller_id')->whereNull('p.annule_le')
            ->whereNotNull('v.billet')->whereNotNull('v.embarque_le')
            ->where('p.tarif_unitaire','>',0)
            ->whereRaw('v.paye_centimes >= ROUND(p.tarif_unitaire * 100)')
            ->distinct()->pluck('p.traveller_id');
        $now = now();
        $expires = $rules['mois'] ? $now->copy()->addMonthsNoOverflow($rules['mois']) : null;
        foreach ($owners as $owner) {
            $keys = ['traveller_id'=>$owner,'Idcource'=>$course->getKey()];
            if (DB::table('credits_fidelite')->where($keys)->exists()) continue;
            DB::table('credits_fidelite')->insert($keys+['Idagence'=>$agency,'points'=>$rules['points'],
                'credite_le'=>$now,'expire_le'=>$expires]);
        }
    }
}
