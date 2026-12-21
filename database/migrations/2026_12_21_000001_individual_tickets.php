<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('voyageurs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('Idpassager')->constrained('passagers', 'Idpassager')->cascadeOnDelete();
            $t->string('nom')->nullable();
            $t->unsignedInteger('siege')->nullable();
            $t->string('billet')->nullable()->unique();
            $t->dateTime('embarque_le')->nullable();
            $t->unique(['Idpassager', 'siege']);
        });
        DB::table('passagers')->chunkById(100, function ($rows) {
            foreach ($rows as $row) {
                $seats = json_decode($row->sieges ?? '[]', true);
                for ($i = 0; $i < $row->nombre_sieges; $i++) {
                    DB::table('voyageurs')->insert([
                        'Idpassager' => $row->Idpassager, 'siege' => $seats[$i] ?? null,
                        'nom' => $i === 0 ? $row->nomPassager : null,
                        'billet' => $i === 0 || !$row->billet || $row->annule_le
                            ? ($i === 0 ? $row->billet : null) : 'MTK-'.strtoupper(bin2hex(random_bytes(8))),
                        'embarque_le' => $row->embarque_le,
                    ]);
                }
            }
        }, 'Idpassager');
    }

    public function down(): void
    {
        Schema::dropIfExists('voyageurs');
    }
};
