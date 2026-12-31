<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEXES = [
        'courses' => [
            'courses_agence_depart' => ['Idagence', 'departureTime', 'Idcource'],
            'courses_agence_statut_depart' => ['Idagence', 'statut_enum', 'departureTime', 'Idcource'],
        ],
        'passagers' => ['passagers_course_actifs' => ['Idcource', 'annule_le', 'tarif_unitaire']],
        'colis' => [
            'colis_agence_id' => ['Idagence', 'Idcolis'],
            'colis_agence_statut_id' => ['Idagence', 'statut_enum', 'Idcolis'],
        ],
        'courses_colis' => ['colis_course_liaison' => ['Idcolis', 'Idcource']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            Schema::table($table, function (Blueprint $schema) use ($indexes) {
                foreach ($indexes as $name => $columns) {
                    $schema->index($columns, $name);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            Schema::table($table, function (Blueprint $schema) use ($indexes) {
                foreach (array_keys($indexes) as $name) {
                    $schema->dropIndex($name);
                }
            });
        }
    }
};
