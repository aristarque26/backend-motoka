<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('inbox', function (Blueprint $table) {
            $table->id('IdNotification');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('Idagence')->nullable();
            $table->unsignedBigInteger('Idsuccursale')->nullable();
            $table->string('role_enum', 40);
            $table->string('type', 20);
            $table->unsignedBigInteger('resource_id');
            $table->string('titre');
            $table->string('message');
            $table->timestamp('created_at');
            $table->timestamp('lu_le')->nullable();
            $table->index(['user_id','lu_le','IdNotification']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox');
    }
};
