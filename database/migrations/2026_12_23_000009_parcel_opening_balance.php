<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('colis', fn (Blueprint $t) => $t->json('reprise_paiement')->nullable());
    }

    public function down(): void
    {
        Schema::table('colis', fn (Blueprint $t) => $t->dropColumn('reprise_paiement'));
    }
};
