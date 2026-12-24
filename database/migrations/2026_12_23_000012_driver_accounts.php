<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('reglements_chauffeurs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('Idagence')->constrained('agences','Idagence');
            $t->foreignId('Idsuccursale')->constrained('succursales','Idsuccursale');
            $t->foreignId('Idchauffeur')->constrained('chauffeurs','Idchauffeur');
            $t->foreignId('agent')->constrained('users');
            $t->string('operation',16);
            $t->unsignedBigInteger('centimes');
            $t->string('reference',64);
            $t->string('motif');
            $t->dateTime('created_at');
            $t->unique(['Idsuccursale','reference']);
            $t->index(['Idsuccursale','created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reglements_chauffeurs');
    }
};
