<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Depense extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::saved(function (self $entry) {
            if (!$entry->Idsuccursale || !$entry->Date_Depense) return;
            \App\Services\MonthlyBudget::refresh(['Idagence'=>$entry->Idagence,'Idsuccursale'=>$entry->Idsuccursale,
                'devise'=>$entry->devise ?? 'CDF','mois'=>$entry->Date_Depense->copy()->setTimezone('Africa/Lubumbashi')->format('Y-m')]);
        });
        static::saved(fn (self $entry) => \App\Services\FinanceControl::entry($entry));
        static::saving(function (self $entry) {
            CashDay::guardEntry($entry->Idsuccursale, $entry->devise ?? 'CDF', $entry->Date_Depense);
        });
    }

    protected $table = 'depenses';
    protected $primaryKey = 'IdDepense';
    public $incrementing = true;
    protected $keyType = 'int';

    protected $hidden = ['reference_saisie'];

    protected $fillable = [
        'Idcource', 'Idvehicule', 'litres', 'poste',
        'reference_saisie', 'saisi_par', 'devise', 'mode_paiement_Enum',
        'Libelle',
        'Montant',
        'typeDepense_ENUM',
        'Date_Depense',
        'justificatif_url',
        'Idsuccursale',
        'Idagence'
    ];

    protected $casts = [
        'annule_le' => 'datetime',
        'Date_Depense' => 'datetime',
        'Montant' => 'decimal:2', 'litres' => 'decimal:2',
    ];

    // Relations
    public function agence()
    {
        return $this->belongsTo(Agence::class, 'Idagence', 'Idagence');
    }

    public function succursale()
    {
        return $this->belongsTo(Succursale::class, 'Idsuccursale', 'Idsuccursale');
    }

    public function maintenance()
    {
        return $this->belongsTo(Maintenance::class, 'IdMaintenance', 'IdMaintenance');
    }
}