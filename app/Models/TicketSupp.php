<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TicketSupp extends Model
{
    use HasFactory;

    protected $table = 'tickets_supps';
    protected $primaryKey = 'IdTicketSupp';
    public $incrementing = true;
    protected $keyType = 'int';

    protected $fillable = [
        'numero_ticket',
        'sujet',
        'message',
        'priorite_ENUM',
        'statut_ENUM',
        'categorie',
        'resolution',
        'Idutilisateur'
    ];

    protected $hidden = ['source_id'];

    public function agence()
    {
        return $this->belongsTo(Agence::class, 'Idagence', 'Idagence');
    }

    public function responsable()
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    public function utilisateur()
    {
        return $this->belongsTo(User::class, 'Idutilisateur', 'id');
    }
}