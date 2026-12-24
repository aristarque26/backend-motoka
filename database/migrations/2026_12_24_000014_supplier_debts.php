<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('dettes_fournisseurs',function (Blueprint $t) {
            $t->id();
            $t->foreignId('Idagence')->constrained('agences','Idagence');
            $t->foreignId('Idsuccursale')->constrained('succursales','Idsuccursale');
            $t->foreignId('agent')->constrained('users');
            $t->string('fournisseur',80);
            $t->string('facture',40);
            $t->string('categorie',20);
            $t->string('devise',3);
            $t->unsignedBigInteger('centimes');
            $t->dateTime('echeance');
            $t->dateTime('created_at');
            $t->unique(['Idagence','fournisseur','facture']);
        });
        Schema::table('depenses',function (Blueprint $t) {
            $t->foreignId('dette_id')->nullable()->constrained('dettes_fournisseurs');
        });
    }

    public function down(): void
    {
        Schema::table('depenses',fn (Blueprint $t)=>$t->dropConstrainedForeignId('dette_id'));
        Schema::dropIfExists('dettes_fournisseurs');
    }
};
