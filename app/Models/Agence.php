<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Agence extends Model
{
    use HasFactory;

    protected $table = 'agences';
    protected $primaryKey = 'Idagence';
    public $incrementing = true;
    protected $keyType = 'int';

    protected $fillable = [
        'nom',
        'slug',
        'email',
        'telephone',
        'adresse',
        'logo_url',
        'plan_enum',
        'statut_enum',
        'ExpirationDate',
        'password',
        'config_prix_km',
        'config_frais_adhesion',
        'config_commission_defaut',
        'couleur_primaire',
        'IdAbonnement'
    ];

    protected $hidden = ['password','documents_commerciaux','conditions_vente','programme_fidelite'];

    protected $casts = [
        'conditions_vente'=>'array',
        'documents_commerciaux'=>'array',
        'ExpirationDate' => 'datetime',
        'config_prix_km' => 'decimal:2',
        'config_frais_adhesion' => 'decimal:2',
        'config_commission_defaut' => 'decimal:2',
    ];

    public function consumption(): array
    {
        return [
            'succursales' => $this->succursales()->count(),
            'vehicules' => $this->vehicules()->count(),
            'utilisateurs' => $this->users()->count(),
        ];
    }

    public function recordSubscription(string $action, ?string $price = null, ?string $currency = null): void
    {
        \Illuminate\Support\Facades\DB::table('historique_abonnements')->insert([
            'Idagence' => $this->getKey(),
            'user_id' => auth()->id(),
            'action' => $action,
            'plan' => $this->plan_enum,
            'expiration' => $this->ExpirationDate?->toDateString(),
            'tarif' => $price,
            'devise' => $currency,
            'created_at' => now(),
        ]);
    }

    public function applyPlan(array $data): void
    {
        $this->fill($data);
        $action = $this->isDirty('plan_enum') ? 'formule' : ($this->isDirty('ExpirationDate') ? 'expiration' : null);
        $this->save();
        if ($action) {
            $this->recordSubscription($action);
        }
    }

    // Relations
    public function succursales()
    {
        return $this->hasMany(Succursale::class, 'Idagence', 'Idagence');
    }

    public function abonnement()
    {
        return $this->belongsTo(Abonnement::class, 'IdAbonnement', 'IdAbonnement');
    }

    public function vehicules()
    {
        return $this->hasMany(Vehicule::class, 'Idagence', 'Idagence');
    }

    public function chauffeurs()
    {
        return $this->hasMany(Chauffeur::class, 'Idagence', 'Idagence');
    }

    public function courses()
    {
        return $this->hasMany(Course::class, 'Idagence', 'Idagence');
    }

    public function users()
    {
        return $this->hasMany(User::class, 'Idagence', 'Idagence');
    }

    public function depenses()
    {
        return $this->hasMany(Depense::class, 'Idagence', 'Idagence');
    }

    public function notifications()
    {
        return $this->hasMany(Notification::class, 'Idagence', 'Idagence');
    }

    public function clients()
    {
        return $this->hasMany(Client::class, 'Idagence', 'Idagence');
    }
}