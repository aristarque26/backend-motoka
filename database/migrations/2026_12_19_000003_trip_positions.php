<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('trip_positions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('Idcource')->constrained('courses', 'Idcource')->cascadeOnDelete();
            $table->double('latitude');
            $table->double('longitude');
            $table->double('precision_m')->nullable();
            $table->timestamp('created_at')->index();
            $table->index(['Idcource', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trip_positions');
    }
};
