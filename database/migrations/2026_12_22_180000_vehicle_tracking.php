<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('vehicules', fn (Blueprint $t) => $t->decimal('km_estimes', 18, 2)->default(0));
        Schema::table('inbox', fn (Blueprint $t) => $t->string('alerte_unique', 64)->nullable()->unique());
    }

    public function down(): void
    {
        Schema::table('inbox', function (Blueprint $t) {
            $t->dropUnique(['alerte_unique']);
            $t->dropColumn('alerte_unique');
        });
        Schema::table('vehicules', fn (Blueprint $t) => $t->dropColumn('km_estimes'));
    }
};
