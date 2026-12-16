<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('depenses', function (Blueprint $table) {
            $table->string('devise', 3)->default('CDF');
            $table->string('mode_paiement_Enum', 30)->nullable();
        });
        Schema::table('transactions_finances', function (Blueprint $table) {
            $table->decimal('montant', 15, 2)->change();
        });
        foreach (['transactions_finances', 'depenses'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('reference_saisie', 64)->nullable()->unique();
                $table->unsignedBigInteger('saisi_par')->nullable();
                $table->timestamp('annule_le')->nullable();
                $table->unsignedBigInteger('annule_par')->nullable();
                $table->string('motif_annulation')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['transactions_finances', 'depenses'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropUnique(['reference_saisie']);
                $table->dropColumn(['reference_saisie', 'saisi_par', 'annule_le', 'annule_par', 'motif_annulation']);
            });
        }
        Schema::table('depenses', fn (Blueprint $table) => $table->dropColumn(['devise', 'mode_paiement_Enum']));
        Schema::table('transactions_finances', fn (Blueprint $table) => $table->integer('montant')->change());
    }
};
