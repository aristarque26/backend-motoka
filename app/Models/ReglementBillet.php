<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReglementBillet extends Model
{
    protected static function booted(): void
    {
        static::saving(function (self $entry) {
            CashDay::guardEntry($entry->Idsuccursale, $entry->devise ?? 'CDF', $entry->created_at);
        });
    }

    protected $table = 'reglements_billets';
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = [
        'centimes' => 'integer', 'voyageur_id' => 'integer', 'agent_id' => 'integer',
        'repartition' => 'array', 'created_at' => 'datetime',
    ];
}
