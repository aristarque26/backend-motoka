<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('colis', function (Blueprint $table) {
            $table->foreignId('Idsuccursale_destination')->nullable()->constrained('succursales','Idsuccursale');
        });
        DB::table('colis')->whereNotNull('Idsuccursale_reception')
            ->update(['Idsuccursale_destination'=>DB::raw('Idsuccursale_reception')]);
        DB::table('courses_colis as link')->join('courses as c','c.Idcource','=','link.Idcource')
            ->where('c.statut_enum','!=','annulee')->whereNotNull('c.Idsuccursale_arrivee')
            ->orderByDesc('link.created_at')->select('link.Idcolis','c.Idsuccursale_arrivee')
            ->chunk(500, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('colis')->where('Idcolis',$row->Idcolis)->whereNull('Idsuccursale_destination')
                        ->update(['Idsuccursale_destination'=>$row->Idsuccursale_arrivee]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('colis', fn (Blueprint $table) => $table->dropConstrainedForeignId('Idsuccursale_destination'));
    }
};
