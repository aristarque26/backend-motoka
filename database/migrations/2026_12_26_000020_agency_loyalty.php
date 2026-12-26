<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('agences', fn(Blueprint $t) => $t->json('programme_fidelite')->nullable());
        Schema::create('credits_fidelite', function(Blueprint $t) {
            $t->id();
            $t->foreignId('Idagence')->constrained('agences','Idagence')->cascadeOnDelete();
            $t->foreignId('traveller_id')->constrained('travellers')->cascadeOnDelete();
            $t->foreignId('Idcource')->constrained('courses','Idcource')->restrictOnDelete();
            $t->unsignedInteger('points');
            $t->dateTime('credite_le');
            $t->dateTime('expire_le')->nullable();
            $t->unique(['traveller_id','Idcource']);
            $t->index(['traveller_id','Idagence','expire_le']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credits_fidelite');
        Schema::table('agences', fn(Blueprint $t) => $t->dropColumn('programme_fidelite'));
    }
};
