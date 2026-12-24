<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('plafonds_depenses',function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('Idagence');
            $t->unsignedBigInteger('agent');
            $t->string('devise',3);
            $t->unsignedBigInteger('centimes');
            $t->unique(['Idagence','agent','devise']);
        });
        Schema::create('demandes_depenses',function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('Idagence');
            $t->unsignedBigInteger('Idsuccursale')->nullable();
            $t->unsignedBigInteger('agent');
            $t->string('devise',3);
            $t->string('reference',64)->unique();
            $t->json('saisie');
            $t->string('etat')->default('attente');
            $t->dateTime('created_at');
            $t->index(['Idagence','devise','etat']);
        });
        Schema::create('journal_financier',function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('Idagence');
            $t->unsignedBigInteger('Idsuccursale')->nullable();
            $t->unsignedBigInteger('agent')->nullable();
            $t->string('devise',3);
            $t->string('action');
            $t->string('libelle');
            $t->bigInteger('centimes')->nullable();
            $t->string('motif')->nullable();
            $t->boolean('alerte')->default(false);
            $t->dateTime('created_at');
            $t->index(['Idagence','devise','Idsuccursale']);
        });
    }
    public function down(): void
    {
        foreach (['journal_financier','demandes_depenses','plafonds_depenses'] as $table) Schema::dropIfExists($table);
    }
};
