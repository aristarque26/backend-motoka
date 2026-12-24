<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TransactionFinance extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::saved(fn (self $entry) => \App\Services\FinanceControl::entry($entry));
        static::saving(function (self $entry) {
            if ($entry->ventilation) return;
            CashDay::guardEntry($entry->Idsuccursale, $entry->devise ?? 'CDF', $entry->Date_Paiement);
        });
    }

    protected $table = 'transactions_finances';
    protected $primaryKey = 'IdTransactionFinance';
    public $incrementing = true;
    protected $keyType = 'int';

    protected $hidden = ['reference_saisie'];

    protected $fillable = [
        'reference_saisie', 'saisi_par', 'ventilation',
        'montant',
        'devise',
        'mode_paiement_Enum',
        'reference_paiement',
        'Type_Transaction_Enum',
        'description',
        'Date_Paiement',
        'Idcource',
        'Idagence',
        'Idchauffeur',
        'Idsuccursale'
    ];

    protected $casts = [
        'ventilation'=>'boolean',
        'annule_le' => 'datetime',
        'Date_Paiement' => 'datetime',
        'montant' => 'decimal:2',
    ];

    // Relations
    public function course()
    {
        return $this->belongsTo(Course::class, 'Idcource', 'Idcource');
    }

    public function agence()
    {
        return $this->belongsTo(Agence::class, 'Idagence', 'Idagence');
    }

    public function chauffeur()
    {
        return $this->belongsTo(Chauffeur::class, 'Idchauffeur', 'Idchauffeur');
    }

    public function succursale()
    {
        return $this->belongsTo(Succursale::class, 'Idsuccursale', 'Idsuccursale');
    }
}
