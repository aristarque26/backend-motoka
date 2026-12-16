<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('maintenances', function (Blueprint $table) {
            $table->integer('prochain_km')->nullable();
            $table->string('reference', 64)->nullable();
            $table->unique(['Idvehicule', 'reference']);
        });
        Schema::table('depenses', function (Blueprint $table) {
            $table->foreignId('IdMaintenance')->nullable()->unique()->constrained('maintenances', 'IdMaintenance');
        });
    }

    public function down(): void
    {
        Schema::table('depenses', function (Blueprint $table) {
            $table->dropUnique(['IdMaintenance']);
            $table->dropConstrainedForeignId('IdMaintenance');
        });
        Schema::table('maintenances', function (Blueprint $table) {
            $table->dropUnique(['Idvehicule', 'reference']);
            $table->dropColumn(['prochain_km', 'reference']);
        });
    }
};
