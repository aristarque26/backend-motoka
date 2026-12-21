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

    protected $hidden = ['reference'];

    protected $fillable = [
        'reference', 'tarif_unitaire', 'sieges',
        'nomPassager',
        'telephone',
        'nombre_sieges',
        'tarif_paye',
        'devise',
        'Idcource',
        'Idagence'
    ];

    protected $casts = [
        'sieges' => 'array', 'embarque_le' => 'datetime',
        'tarif_unitaire' => 'decimal:2',
        'annule_le' => 'datetime',
        'nombre_sieges' => 'integer',
        'tarif_paye' => 'decimal:2',
    ];

    protected $with = ['voyageurs'];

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
