<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('passagers', function (Blueprint $table) {
            $table->string('reference', 64)->nullable();
            $table->unique(['Idcource', 'reference']);
            $table->decimal('tarif_unitaire', 15, 2)->nullable();
            $table->string('billet', 32)->nullable()->unique();
            $table->timestamp('annule_le')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('passagers', function (Blueprint $table) {
            $table->dropUnique(['Idcource', 'reference']);
            $table->dropUnique(['billet']);
            $table->dropColumn(['reference', 'tarif_unitaire', 'billet', 'annule_le']);
        });
    }
};
