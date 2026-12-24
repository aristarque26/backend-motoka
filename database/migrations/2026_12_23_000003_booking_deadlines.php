<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('passagers', function (Blueprint $table) {
            $table->unsignedTinyInteger('duree_minutes')->nullable();
            $table->dateTime('echeance_le')->nullable()->index();
            $table->dateTime('expire_le')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('passagers', function (Blueprint $table) {
            $table->dropIndex(['echeance_le']);
            $table->dropColumn(['duree_minutes','echeance_le','expire_le']);
        });
    }
};
