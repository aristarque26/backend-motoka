<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class CashDay extends Model
{
    protected $table = 'journees_caisse';
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = ['bilan'=>'array', 'ouvert_le'=>'datetime', 'ferme_le'=>'datetime'];

    public static function guardEntry($branch, $currency, $date): void
    {
        if (!$branch) return;
        Succursale::whereKey($branch)->lockForUpdate()->firstOrFail();
        $day = Carbon::parse($date)->setTimezone('Africa/Lubumbashi')->toDateString();
        $session = self::where(['Idsuccursale'=>$branch, 'jour'=>$day, 'devise'=>$currency])
            ->lockForUpdate()->first();
        abort_if($session?->ferme_le, 409, 'La caisse de cette journée est clôturée pour cette devise.');
    }
}
