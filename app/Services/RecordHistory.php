<?php

namespace App\Services;

use Illuminate\Http\Request;

class RecordHistory
{
    public static function page(Request $request, $query)
    {
        $request->validate(['page'=>'integer|min:1', 'taille'=>'integer|in:5,20']);
        return $query->paginate($request->integer('taille', 20));
    }

    public static function courses(Request $request, $query)
    {
        $request->validate([
            'q'=>'nullable|string|max:100', 'statut'=>'nullable|in:en_attente,en_cours,termine,annulee',
            'debut'=>'nullable|date_format:Y-m-d', 'fin'=>'nullable|date_format:Y-m-d',
        ]);
        abort_if($request->filled(['debut','fin']) && $request->debut > $request->fin, 422, 'Période invalide.');
        if ($request->filled('statut')) {
            $query->where('statut_enum', $request->statut);
        }
        if ($request->filled('q')) {
            $term = trim($request->q);
            $query->where(function ($q) use ($term) {
                $q->where('nomCourse', 'like', "%$term%")->orWhere('AdresseDepart', 'like', "%$term%")
                    ->orWhere('AdresseArrive', 'like', "%$term%");
                if (ctype_digit($term)) {
                    $q->orWhere('Idcource', (int) $term);
                }
            });
        }
        foreach (['debut'=>'>=', 'fin'=>'<='] as $key => $op) {
            if ($request->filled($key)) {
                $query->whereDate(\Illuminate\Support\Facades\DB::raw('COALESCE(departureTime, created_at)'), $op, $request->input($key));
            }
        }
        return self::page($request, $query->select('Idcource','nomCourse','statut_enum','departureTime',
            'created_at','AdresseDepart','AdresseArrive','PrixReel')->latest('Idcource'));
    }
}
