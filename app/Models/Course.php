<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Course extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::saving(function (Course $course) {
            if ($course->isDirty('publiee')) {
                $course->publication_le = $course->publiee ? now()->format('Y-m-d H:i:s.u') : null;
            }
        });
    }

    protected $table = 'courses';
    protected $primaryKey = 'Idcource';
    public $incrementing = true;
    protected $keyType = 'int';

    protected $fillable = [
        'reference_creation',
        'nomCourse', 'publiee', 'marge_guichet',
        'type_course',
        'Iditinerary',
        'departureTime', 'arrivalTime',
        'passengers',
        'load',
        'poids_total',
        'AdresseDepart',
        'LatitudeDepart',
        'LongitudeDepart',
        'AdresseArrive',
        'LatitudeArrivee',
        'LongitudeArrive',
        'Distance_Km',
        'PrixEstime',
        'PrixReel',
        'frais_fret',
        'montant_chauffeur',
        'montant_agence',
        'paye_a',
        'statut_enum',
        'Idclient',
        'Idchauffeur',
        'Idvehicule',
        'Idagence',
        'Idsuccursale', 'Idsuccursale_arrivee',
    ];

    public function origine()
    {
        return $this->belongsTo(Succursale::class, 'Idsuccursale', 'Idsuccursale');
    }

    public function destination()
    {
        return $this->belongsTo(Succursale::class, 'Idsuccursale_arrivee', 'Idsuccursale');
    }

    protected $hidden = ['reference_creation','bilan_cloture','commission_salarie','depart_reference','arrivee_reference'];

    protected $casts = [
        'bilan_cloture'=>'array',
        'publiee' => 'boolean', 'marge_guichet' => 'integer',
        'plan_sieges' => 'array',
        'passages' => 'array',
        'depart_signale_le' => 'datetime', 'arrivee_signale_le' => 'datetime',
        'depart_confirme_le' => 'datetime', 'arrivee_confirme_le' => 'datetime',
        'terminee_le' => 'datetime', 'commission_salarie' => 'decimal:2',
        'departureTime' => 'datetime', 'arrivalTime' => 'datetime',
        'poids_total' => 'decimal:2',
        'LatitudeDepart' => 'decimal:8',
        'LongitudeDepart' => 'decimal:8',
        'LatitudeArrivee' => 'decimal:8',
        'LongitudeArrive' => 'decimal:8',
        'Distance_Km' => 'decimal:2',
        'PrixEstime' => 'decimal:2',
        'PrixReel' => 'decimal:2',
        'frais_fret' => 'decimal:2',
        'montant_chauffeur' => 'decimal:2',
        'montant_agence' => 'decimal:2',
    ];

    protected $appends = ['id'];

    public function getIdAttribute()
    {
        return $this->attributes['Idcource'] ?? null;
    }

    // Relations
    public function itinerary()
    {
        return $this->belongsTo(Itinerary::class, 'Iditinerary', 'Iditinerary');
    }

    public function client()
    {
        return $this->belongsTo(Client::class, 'Idclient', 'Idclient');
    }

    public function scopeWithSeatAvailability($query)
    {
        return $query->addSelect(['courses.Idvehicule','courses.passengers'])
            ->with('vehicule:Idvehicule,CapacitePassagers,Capacite,plan_sieges')
            ->withSum(['passagers as places_prises' => fn ($q) => $q->whereNull('annule_le')
                ->where(fn ($p) => $p->whereNull('echeance_le')->orWhere('echeance_le','>',now())
                    ->orWhereNotNull('billet')->orWhere('tarif_paye','>',0))], 'nombre_sieges');
    }

    public function availableSeats(): ?int
    {
        $capacity = $this->seatLimit();
        $blocked = count($this->vehicule?->plan_sieges['bloques'] ?? []);
        return $capacity ? max(0, $capacity - $blocked - (int)$this->places_prises) : null;
    }

    public function counterDeadline()
    {
        return $this->departureTime?->copy()->subMinutes($this->marge_guichet ?? 120);
    }

    public function seatLimit(): int
    {
        return (int) ($this->vehicule?->CapacitePassagers ?? $this->vehicule?->Capacite ?? $this->passengers ?? 0);
    }

    public function passagers()
    {
        return $this->hasMany(Passager::class, 'Idcource', 'Idcource');
    }

    public function chauffeur()
    {
        return $this->belongsTo(Chauffeur::class, 'Idchauffeur', 'Idchauffeur');
    }

    public function vehicule()
    {
        return $this->belongsTo(Vehicule::class, 'Idvehicule', 'Idvehicule');
    }

    public function colis()
    {
        return $this->belongsToMany(Colis::class, 'courses_colis', 'Idcource', 'Idcolis')
                    ->withPivot('date_transport')
                    ->withTimestamps();
    }

    // Appelé dans la transaction qui verrouille la course.
    public function attachParcels(array $ids): void
    {
        $items = Colis::whereIn('Idcolis', $ids)->where('Idagence', $this->Idagence)
            ->where('Idsuccursale', $this->Idsuccursale)->lockForUpdate()->get();
        abort_unless($items->count() === count($ids), 422, 'Colis absent ou hors périmètre.');
        foreach ($items as $item) {
            if ($this->colis()->whereKey($item->getKey())->exists()) {
                continue;
            }
            abort_if($item->Idsuccursale_destination && $item->Idsuccursale_destination != $this->Idsuccursale_arrivee,
                422, 'La destination du colis ne correspond pas à la succursale d’arrivée de la course.');
            if (!$item->Idsuccursale_destination && $this->Idsuccursale_arrivee) {
                $item->update(['Idsuccursale_destination'=>$this->Idsuccursale_arrivee]);
            }
            abort_if($item->statut_enum !== 'enregistre' ||
                $item->courses()->where('courses.statut_enum', '!=', 'annulee')->exists(), 409, 'Colis déjà affecté.');
            abort_if($item->Idpassager && !$this->passagers()->whereKey($item->Idpassager)->whereNull('annule_le')->exists(),
                422, 'Réservation incompatible.');
            $this->colis()->attach($item->getKey(), ['date_transport' => now()]);
            if ($this->statut_enum === 'en_cours') {
                $item->update(['statut_enum' => 'en_transit']);
            }
        }
        $limit = $this->vehicule?->CapacitePoids;
        abort_if($limit > 0 && $this->colis()->sum('Poids') > $limit, 422, 'Charge maximale du véhicule dépassée.');
    }

    public function releaseParcels(): void
    {
        $this->colis()->whereIn('colis.statut_enum', ['enregistre', 'en_transit'])
            ->update(['statut_enum' => 'enregistre', 'Idpassager' => null]);
    }

    public function transactions()
    {
        return $this->hasMany(TransactionFinance::class, 'Idcource', 'Idcource');
    }
}