<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('colis', function (Blueprint $t) {
            $t->string('payeur', 20)->nullable();
            $t->unsignedBigInteger('paye_centimes')->default(0);
        });
        Schema::create('reglements_colis', function (Blueprint $t) {
            $t->id();
            $t->foreignId('Idcolis')->constrained('colis','Idcolis');
            $t->foreignId('Idsuccursale')->constrained('succursales','Idsuccursale');
            $t->foreignId('agent_id')->constrained('users');
            $t->string('reference',64);
            $t->unique(['Idcolis','reference']);
            $t->string('nature',20);
            $t->string('mode',25);
            $t->string('devise',3);
            $t->unsignedBigInteger('centimes');
            $t->unsignedBigInteger('solde_centimes');
            $t->string('motif')->nullable();
            $t->dateTime('created_at');
            $t->index(['Idsuccursale','devise','created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reglements_colis');
        Schema::table('colis', fn (Blueprint $t) => $t->dropColumn(['payeur','paye_centimes']));
    }
};
