<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->foreignId('Idsuccursale_arrivee')->nullable()->constrained('succursales', 'Idsuccursale');
            foreach (['depart', 'arrivee'] as $step) {
                $table->timestamp($step.'_signale_le')->nullable();
                $table->timestamp($step.'_confirme_le')->nullable();
                $table->unsignedBigInteger($step.'_confirme_par')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('Idsuccursale_arrivee');
            foreach (['depart', 'arrivee'] as $step) {
                $table->dropColumn([$step.'_signale_le', $step.'_confirme_le', $step.'_confirme_par']);
            }
        });
    }
};
