<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('passagers',fn(Blueprint $t)=>$t->json('avantage')->nullable());
        Schema::create('utilisations_fidelite',function(Blueprint $t) {
            $t->foreignId('Idpassager')->constrained('passagers','Idpassager')->cascadeOnDelete();
            $t->foreignId('credit_id')->constrained('credits_fidelite')->cascadeOnDelete();
            $t->unsignedInteger('points');
            $t->primary(['Idpassager','credit_id']);
            $t->index('credit_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('utilisations_fidelite');
        Schema::table('passagers',fn(Blueprint $t)=>$t->dropColumn('avantage'));
    }
};
