<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Itinerary extends Model
{
    use HasFactory;

    protected $table = 'itineraries';
    protected $primaryKey = 'Iditinerary';
    public $incrementing = true;
    protected $keyType = 'int';

    protected $fillable = [
        'etapes',
        'nom',
        'adresse_depart',
        'latitude_depart',
        'longitude_depart',
        'adresse_arrivee',
        'latitude_arrivee',
        'longitude_arrivee',
        'distance_km_estimee',
        'prix_estime',
        'prix_base_passager',
        'Idagence',
        'Idsuccursale',
        'Idsuccursale_depart',
        'Idsuccursale_arrivee'
    ];

    protected $casts = [
        'etapes' => 'array',
        'latitude_depart' => 'decimal:8',
        'longitude_depart' => 'decimal:8',
        'latitude_arrivee' => 'decimal:8',
        'longitude_arrivee' => 'decimal:8',
        'distance_km_estimee' => 'decimal:2',
        'prix_estime' => 'decimal:2',
        'prix_base_passager' => 'decimal:2',
    ];

    public function scopeForBranch($query, ?int $branch)
    {
        if (!$branch) {
            return $query;
        }
        return $query->where(fn ($q) => $q->where('Idsuccursale', $branch)
            ->orWhere(fn ($q) => $q->whereNull('Idsuccursale')
                ->where(fn ($q) => $q->whereNull('Idsuccursale_depart')->orWhere('Idsuccursale_depart', $branch))));
    }

    public function agence()
    {
        return $this->belongsTo(Agence::class, 'Idagence', 'Idagence');
    }

    public function succursale()
    {
        return $this->belongsTo(Succursale::class, 'Idsuccursale', 'Idsuccursale');
    }

    public function branchDepart()
    {
        return $this->belongsTo(Succursale::class, 'Idsuccursale_depart', 'Idsuccursale');
    }

    public function branchArrivee()
    {
        return $this->belongsTo(Succursale::class, 'Idsuccursale_arrivee', 'Idsuccursale');
    }

    public function courses()
    {
        return $this->hasMany(Course::class, 'Iditinerary', 'Iditinerary');
    }
}
