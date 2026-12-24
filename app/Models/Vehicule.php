<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Vehicule extends Model
{
    use HasFactory;

    protected $table = 'vehicules';
    protected $primaryKey = 'Idvehicule';
    public $incrementing = true;
    protected $keyType = 'int';

    protected $fillable = [
        'immatriculation',
        'TypeVehicule',
        'marque',
        'modele',
        'couleur',
        'annee',
        'Capacite',
        'CapacitePassagers',
        'CapacitePoids',
        'VolumeBagages',
        'statut_enum',
        'Date_Expir_Assurance',
        'visiteTech',
        'kilometrage',
        'km_estimes',
        'proprietaire_type',
        'commission_fixe_course',
        'Idchauffeur',
        'Idagence',
        'Idsuccursale'
    ];

    protected $casts = [
        'plan_sieges' => 'array',
        'annee' => 'datetime',
        'Date_Expir_Assurance' => 'datetime',
        'visiteTech' => 'datetime',
        'CapacitePoids' => 'decimal:2',
        'VolumeBagages' => 'decimal:2',
        'commission_fixe_course' => 'decimal:2',
    ];

    public function scopeAvailable($query, ?int $branch = null)
    {
        return $query->where('statut_enum', 'disponible')
            ->whereDate('Date_Expir_Assurance', '>=', today())
            ->whereDate('visiteTech', '>=', today())
            ->when($branch, fn ($q) => $q->where(fn ($q) => $q->whereNull('Idsuccursale')->orWhere('Idsuccursale', $branch)))
            ->whereDoesntHave('courses', fn ($q) => $q->where('statut_enum', 'en_cours'));
    }

    // Relations
    public function agence()
    {
        return $this->belongsTo(Agence::class, 'Idagence', 'Idagence');
    }

    public function succursale()
    {
        return $this->belongsTo(Succursale::class, 'Idsuccursale', 'Idsuccursale');
    }

    public function proprietaire()
    {
        return $this->belongsTo(Chauffeur::class, 'Idchauffeur', 'Idchauffeur');
    }

    public function maintenances()
    {
        return $this->hasMany(Maintenance::class, 'Idvehicule', 'Idvehicule');
    }

    public function alertesMaintenance()
    {
        return $this->hasMany(AlerteMaintenance::class, 'Idvehicule', 'Idvehicule');
    }

    public function trackingGPS()
    {
        return $this->hasMany(TrackingGPS::class, 'Idvehicule', 'Idvehicule');
    }

    public function courses()
    {
        return $this->hasMany(Course::class, 'Idvehicule', 'Idvehicule');
    }
}