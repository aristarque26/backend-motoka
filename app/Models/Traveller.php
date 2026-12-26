<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

final class Traveller extends Authenticatable
{
    use HasApiTokens;

    protected $fillable = ['nom','email','telephone','password'];
    protected $hidden = ['password','alertes_fidelite'];
    protected $casts = ['alertes_fidelite'=>'array'];

    public function bookings()
    {
        return $this->hasMany(Passager::class);
    }
}
