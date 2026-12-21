<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('voyageurs', fn (Blueprint $t) => $t->unsignedBigInteger('paye_centimes')->default(0));
        Schema::create('reglements_billets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('Idpassager')->constrained('passagers', 'Idpassager');
            $t->unsignedBigInteger('agent_id');
            $t->unsignedBigInteger('Idsuccursale')->nullable();
            $t->string('reference', 64);
            $t->unique(['Idpassager', 'reference']);
            $t->string('nature', 20);
            $t->string('mode', 24);
            $t->string('motif')->nullable();
            $t->unsignedBigInteger('voyageur_id')->nullable();
            $t->unsignedBigInteger('centimes');
            $t->json('repartition');
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reglements_billets');
        Schema::table('voyageurs', fn (Blueprint $t) => $t->dropColumn('paye_centimes'));
    }
};
