<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courses', fn (Blueprint $t) => $t->unsignedSmallInteger('marge_guichet')->default(120));
        Schema::table('passagers', fn (Blueprint $t) => $t->boolean('au_guichet')->default(false));
    }

    public function down(): void
    {
        Schema::table('passagers', fn (Blueprint $t) => $t->dropColumn('au_guichet'));
        Schema::table('courses', fn (Blueprint $t) => $t->dropColumn('marge_guichet'));
    }
};
