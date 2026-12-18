<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('tickets_supps', function (Blueprint $table) {
            $table->string('niveau', 16)->default('interne')->index();
            $table->unsignedBigInteger('source_id')->nullable()->unique();
        });
        DB::table('tickets_supps')->whereNull('Idagence')->update(['niveau'=>'motoka']);
        DB::table('tickets_supps')->where('niveau', 'interne')
            ->whereIn('responsable_id', DB::table('users')->select('id')->where('role_enum', 'superAdmin'))
            ->update(['responsable_id'=>null]);
    }

    public function down(): void
    {
        Schema::table('tickets_supps', function (Blueprint $table) {
            $table->dropUnique(['source_id']);
            $table->dropIndex(['niveau']);
            $table->dropColumn(['niveau', 'source_id']);
        });
    }
};
