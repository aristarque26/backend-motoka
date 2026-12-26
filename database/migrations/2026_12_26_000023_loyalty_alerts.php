<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('travellers',fn(Blueprint $t)=>$t->json('alertes_fidelite')->nullable());
    }

    public function down(): void
    {
        Schema::table('travellers',fn(Blueprint $t)=>$t->dropColumn('alertes_fidelite'));
    }
};
