<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('itineraries', fn (Blueprint $t) => $t->json('etapes')->nullable());
        Schema::table('courses', fn (Blueprint $t) => $t->json('passages')->nullable());
    }

    public function down(): void
    {
        Schema::table('courses', fn (Blueprint $t) => $t->dropColumn('passages'));
        Schema::table('itineraries', fn (Blueprint $t) => $t->dropColumn('etapes'));
    }
};
