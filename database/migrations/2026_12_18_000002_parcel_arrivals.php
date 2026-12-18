<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('colis', function (Blueprint $table) {
            $table->foreignId('Idsuccursale_reception')->nullable()->constrained('succursales', 'Idsuccursale');
            $table->timestamp('recu_le')->nullable();
            $table->unsignedBigInteger('retire_par')->nullable();
        });
        DB::table('courses')->where('statut_enum', 'termine')->whereNotNull('arrivee_confirme_le')
            ->whereNotNull('Idsuccursale_arrivee')->eachById(function ($course) {
                DB::table('colis')->where('Idagence', $course->Idagence)
                    ->whereIn('Idcolis', DB::table('courses_colis')->select('Idcolis')->where('Idcource', $course->Idcource))
                    ->update(['Idsuccursale_reception' => $course->Idsuccursale_arrivee, 'recu_le' => $course->arrivee_confirme_le]);
            }, 100, 'Idcource');
    }

    public function down(): void
    {
        Schema::table('colis', function (Blueprint $table) {
            $table->dropConstrainedForeignId('Idsuccursale_reception');
            $table->dropColumn(['recu_le', 'retire_par']);
        });
    }
};
