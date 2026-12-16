<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('colis', function (Blueprint $table) {
            $table->string('telephone_destinataire', 50)->nullable();
            $table->decimal('tarif_kg', 15, 2)->nullable();
            $table->unsignedTinyInteger('essais_otp')->default(0);
            $table->timestamp('livre_le')->nullable();
            $table->timestamp('recupere_le')->nullable();
            $table->string('reference', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('colis', function (Blueprint $table) {
            $table->dropUnique(['reference']);
            $table->dropColumn(['telephone_destinataire', 'tarif_kg', 'essais_otp', 'livre_le', 'recupere_le', 'reference']);
        });
    }
};
