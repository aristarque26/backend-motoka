<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->timestamp('terminee_le')->nullable();
            $table->decimal('commission_salarie', 15, 2)->nullable();
        });
        Schema::table('salaire_chauffeurs', function (Blueprint $table) {
            $table->unique(['Idchauffeur', 'Annee', 'Mois'], 'paie_par_mois');
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedBigInteger('prepare_par')->nullable();
            $table->unsignedBigInteger('paye_par')->nullable();
            $table->string('mode_paiement', 30)->nullable();
        });
        Schema::table('depenses', function (Blueprint $table) {
            $table->foreignId('IdSalaireChauffeur')->nullable()->unique()
                ->constrained('salaire_chauffeurs', 'IdSalaireChauffeur');
        });
    }

    public function down(): void
    {
        Schema::table('depenses', function (Blueprint $table) {
            $table->dropUnique(['IdSalaireChauffeur']);
            $table->dropConstrainedForeignId('IdSalaireChauffeur');
        });
        Schema::table('salaire_chauffeurs', function (Blueprint $table) {
            $table->dropUnique('paie_par_mois');
            $table->dropColumn(['revision', 'prepare_par', 'paye_par', 'mode_paiement']);
        });
        Schema::table('courses', fn (Blueprint $table) => $table->dropColumn(['terminee_le', 'commission_salarie']));
    }
};
