<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['vehicules','courses'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->json('plan_sieges')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['courses','vehicules'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('plan_sieges'));
        }
    }
};
