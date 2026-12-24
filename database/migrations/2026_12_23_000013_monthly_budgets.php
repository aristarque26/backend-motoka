<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('budgets_mensuels', function (Blueprint $t) {
            $t->id();
            $t->foreignId('Idagence')->constrained('agences','Idagence');
            $t->foreignId('Idsuccursale')->constrained('succursales','Idsuccursale');
            $t->string('mois',7);
            $t->string('devise',3);
            $t->json('postes');
            $t->json('seuils')->nullable();
            $t->unsignedInteger('revision');
            $t->foreignId('agent')->constrained('users');
            $t->dateTime('updated_at');
            $t->unique(['Idsuccursale','mois','devise']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budgets_mensuels');
    }
};
