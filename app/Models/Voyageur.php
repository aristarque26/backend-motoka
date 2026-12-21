<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Voyageur extends Model
{
    public $timestamps = false;
    protected $fillable = ['nom', 'siege'];
    protected $casts = ['paye_centimes' => 'integer', 'embarque_le' => 'datetime', 'siege' => 'integer'];
}
