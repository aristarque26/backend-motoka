<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Passager extends Model
{
    use HasFactory;

    protected $table = 'passagers';
    protected $primaryKey = 'Idpassager';
    public $incrementing = true;
    protected $keyType = 'int';

    protected $hidden = ['reference','traveller_id','booking_key'];

    protected $fillable = [
        'reference', 'duree_minutes', 'echeance_le', 'tarif_unitaire', 'sieges',
        'nomPassager',
        'telephone',
        'nombre_sieges',
        'tarif_paye',
        'devise',
        'Idcource',
        'Idagence'
    ];

    protected $casts = [
        'avantage'=>'array',
        'conditions_vente'=>'array',
        'sieges' => 'array', 'embarque_le' => 'datetime',
        'tarif_unitaire' => 'decimal:2',
        'au_guichet'=>'boolean', 'annule_le' => 'datetime', 'expire_le' => 'datetime', 'echeance_le' => 'datetime', 'duree_minutes' => 'integer',
        'nombre_sieges' => 'integer',
        'tarif_paye' => 'decimal:2',
    ];

    protected $with = ['voyageurs'];

    public static function expireDue(?int $courseId = null): int
    {
        $now = now();
        return self::query()->when($courseId !== null, fn ($q) => $q->where('Idcource', $courseId))
            ->where('echeance_le', '<=', $now)->whereNull('annule_le')->whereNull('billet')
            ->whereNotNull('tarif_unitaire')->where('tarif_paye', 0)
            ->update(['annule_le'=>$now, 'expire_le'=>\Illuminate\Support\Facades\DB::raw('echeance_le'), 'echeance_le'=>null]);
    }

    public function voyageurs()
    {
        return $this->hasMany(Voyageur::class, 'Idpassager', 'Idpassager')->orderBy('id');
    }

    public function agence()
    {
        return $this->belongsTo(Agence::class, 'Idagence', 'Idagence');
    }

    public function course()
    {
        return $this->belongsTo(Course::class, 'Idcource', 'Idcource');
    }

    public function colis()
    {
        return $this->hasMany(Colis::class, 'Idpassager', 'Idpassager');
    }
}
