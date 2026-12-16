<?php

use Database\Seeders\AbonnementSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        (new AbonnementSeeder())->run();
        foreach (DB::table('abonnements')->pluck('slug', 'IdAbonnement') as $id => $slug) {
            DB::table('agences')->where('plan_enum', $slug)->whereNull('IdAbonnement')
                ->update(['IdAbonnement' => $id]);
        }

        Schema::create('historique_abonnements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('Idagence')->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('action');
            $table->string('plan');
            $table->date('expiration')->nullable();
            $table->decimal('tarif', 15, 2)->nullable();
            $table->string('devise')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('historique_abonnements');
        // Les formules peuvent avoir été personnalisées ou affectées depuis.
    }
};
