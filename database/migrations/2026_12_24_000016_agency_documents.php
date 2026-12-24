<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('agences',function (Blueprint $table) {
            $table->json('documents_commerciaux')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agences',fn (Blueprint $table)=>$table->dropColumn('documents_commerciaux'));
    }
};
