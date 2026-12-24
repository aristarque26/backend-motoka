<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('transferts_caisse',function (Blueprint $t) {
            $t->id();
            $t->foreignId('Idagence')->constrained('agences','Idagence');
            $t->foreignId('origine')->constrained('succursales','Idsuccursale');
            $t->foreignId('destination')->nullable()->constrained('succursales','Idsuccursale');
            $t->string('devise',3);
            $t->unsignedBigInteger('centimes');
            $t->string('reference',64);
            $t->unique(['Idagence','reference']);
            $t->string('motif');
            $t->boolean('demande_siege');
            $t->string('etat',16);
            $t->string('justification')->nullable();
            foreach (['creation','envoi','decision','retour'] as $step) {
                $t->foreignId($step.'_par')->nullable()->constrained('users');
                $t->dateTime($step.'_le')->nullable();
            }
            $t->index(['Idagence','devise','etat']);
            $t->index(['origine','envoi_le']);
            $t->index(['destination','decision_le']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transferts_caisse');
    }
};
