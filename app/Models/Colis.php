<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Colis extends Model
{
    use HasFactory;

    protected $table = 'colis';
    protected $primaryKey = 'Idcolis';
    public $incrementing = true;
    protected $keyType = 'int';

    protected $hidden = ['Otp_valide', 'Otp_genere', 'essais_otp', 'reference'];

    protected $fillable = [
        'telephone_destinataire', 'tarif_kg', 'reference',
        'nomExpediteur',
        'TelephoneExpedit',
        'nomDestinateur',
        'CodeColis',
        'Qr_code_Url',
        'Otp_genere',
        'Otp_valide',
        'statut_enum',
        'Signature_Url',
        'Description',
        'Poids',
        'prix',
        'devise',
        'methode_calcul_prix',
        'Idsuccursale',
        'Idpassager',
        'Idclient',
        'Idagence'
    ];

    protected $casts = [
        'recu_le' => 'datetime',
        'Otp_genere' => 'datetime',
        'tarif_kg' => 'decimal:2',
        'Poids' => 'decimal:2',
        'prix' => 'decimal:2',
    ];

    // Relations
    public function passager()
    {
        return $this->belongsTo(Passager::class, 'Idpassager', 'Idpassager');
    }

    public function client()
    {
        return $this->belongsTo(Client::class, 'Idclient', 'Idclient');
    }

    public function courses()
    {
        return $this->belongsToMany(Course::class, 'courses_colis', 'Idcolis', 'Idcource')
                    ->withPivot('date_transport')
                    ->withTimestamps();
    }

    public function otpValidations()
    {
        return $this->hasMany(OtpValidation::class, 'Idcolis', 'Idcolis');
    }
}