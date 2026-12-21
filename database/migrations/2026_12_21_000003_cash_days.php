<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('journees_caisse', function (Blueprint $t) {
            $t->id();
            $t->foreignId('Idsuccursale')->constrained('succursales', 'Idsuccursale');
            $t->date('jour');
            $t->string('devise', 3);
            $t->unique(['Idsuccursale', 'jour', 'devise']);
            $t->bigInteger('fond');
            $t->unsignedBigInteger('ouvert_par');
            $t->timestamp('ouvert_le');
            $t->bigInteger('compte')->nullable();
            $t->bigInteger('ecart')->nullable();
            $t->string('motif')->nullable();
            $t->unsignedBigInteger('ferme_par')->nullable();
            $t->timestamp('ferme_le')->nullable();
            $t->json('bilan')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journees_caisse');
    }
};
