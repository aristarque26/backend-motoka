<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $t) {
            $t->boolean('publiee')->default(false);
            $t->index(['publiee','statut_enum','departureTime'], 'public_departures');
        });
    }

    public function down(): void
    {
        Schema::table('courses', function (Blueprint $t) {
            $t->dropIndex('public_departures');
            $t->dropColumn('publiee');
        });
    }
};
