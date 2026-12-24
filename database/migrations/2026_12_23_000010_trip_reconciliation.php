<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const MODES = ['especes','carte_bancaire','m_pesa','orange_money','airtel_money'];

    public function up(): void
    {
        Schema::table('transactions_finances', function (Blueprint $t) {
            $t->enum('mode_paiement_Enum', self::MODES)->nullable()->change();
            $t->boolean('ventilation')->default(false);
        });
        Schema::table('courses', fn (Blueprint $t) => $t->json('bilan_cloture')->nullable());
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('transactions_finances')->whereNull('mode_paiement_Enum')->exists()) {
            throw new RuntimeException('Des ventilations sans moyen de paiement sont à conserver.');
        }
        Schema::table('transactions_finances', function (Blueprint $t) {
            $t->enum('mode_paiement_Enum', self::MODES)->nullable(false)->change();
            $t->dropColumn('ventilation');
        });
        Schema::table('courses', fn (Blueprint $t) => $t->dropColumn('bilan_cloture'));
    }
};
