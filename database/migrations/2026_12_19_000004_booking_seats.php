<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('courses', fn (Blueprint $t) => $t->dateTime('arrivalTime')->nullable());
        Schema::table('passagers', function (Blueprint $t) {
            $t->json('sieges')->nullable();
            $t->dateTime('embarque_le')->nullable();
        });
        DB::table('passagers')->whereNull('annule_le')->select('Idcource')->distinct()->orderBy('Idcource')
            ->chunk(100, function ($courses) {
                foreach ($courses as $course) {
                    $next = 1;
                    foreach (DB::table('passagers')->where('Idcource', $course->Idcource)->whereNull('annule_le')
                        ->orderBy('Idpassager')->get() as $row) {
                        if ($row->nombre_sieges < 1) continue;
                        $seats = range($next, $next + $row->nombre_sieges - 1);
                        DB::table('passagers')->where('Idpassager', $row->Idpassager)->update(['sieges'=>json_encode($seats)]);
                        $next += $row->nombre_sieges;
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('courses', fn (Blueprint $t) => $t->dropColumn('arrivalTime'));
        Schema::table('passagers', fn (Blueprint $t) => $t->dropColumn(['sieges', 'embarque_le']));
    }
};
