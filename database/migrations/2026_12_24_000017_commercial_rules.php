<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['agences','passagers'] as $table) {
            Schema::table($table,fn (Blueprint $t)=>$t->json('conditions_vente')->nullable());
        }
    }
    public function down(): void
    {
        foreach (['agences','passagers'] as $table) {
            Schema::table($table,fn (Blueprint $t)=>$t->dropColumn('conditions_vente'));
        }
    }
};
