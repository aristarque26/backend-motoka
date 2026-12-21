<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('depenses', function (Blueprint $t) {
            $t->foreignId('Idcource')->nullable()->constrained('courses','Idcource');
            $t->foreignId('Idvehicule')->nullable()->constrained('vehicules','Idvehicule');
            $t->decimal('litres',10,2)->nullable();
            $t->string('poste',24)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('depenses', function (Blueprint $t) {
            $t->dropConstrainedForeignId('Idcource');
            $t->dropConstrainedForeignId('Idvehicule');
            $t->dropColumn(['litres','poste']);
        });
    }
};
