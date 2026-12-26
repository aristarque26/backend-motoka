<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('courses', fn(Blueprint $t) => $t->dateTime('publication_le',6)->nullable());
        Schema::table('agences_favorites', fn(Blueprint $t) => $t->dateTime('depuis',6)->nullable());
        Schema::create('avis_agences',function(Blueprint $t) {
            $t->id();
            $t->foreignId('traveller_id')->constrained('travellers')->cascadeOnDelete();
            $t->foreignId('Idcource')->constrained('courses','Idcource')->cascadeOnDelete();
            $t->foreignId('Idagence')->constrained('agences','Idagence')->cascadeOnDelete();
            $t->unsignedTinyInteger('note');
            $t->string('commentaire',400)->nullable();
            $t->timestamp('created_at');
            $t->unique(['traveller_id','Idcource']);
            $t->index(['Idagence','id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('avis_agences');
        Schema::table('agences_favorites',fn(Blueprint $t) => $t->dropColumn('depuis'));
        Schema::table('courses',fn(Blueprint $t) => $t->dropColumn('publication_le'));
    }
};
