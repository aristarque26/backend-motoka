<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('recompenses_fidelite', function(Blueprint $t) {
            $t->id();
            $t->foreignId('Idagence')->constrained('agences','Idagence')->cascadeOnDelete();
            $t->string('nom',80);
            $t->string('type',20);
            $t->unsignedInteger('valeur')->nullable();
            $t->unsignedInteger('points');
            $t->boolean('active')->default(false);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['Idagence','active','points']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recompenses_fidelite');
    }
};
