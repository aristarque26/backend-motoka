<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('push_preferences', function (Blueprint $t) {
            $t->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $t->json('disabled');
        });
        Schema::create('push_devices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('session_id')->unique()->constrained('personal_access_tokens')->cascadeOnDelete();
            $t->string('fingerprint',64)->unique();
            $t->text('token');
            $t->string('platform',10);
            $t->unsignedBigInteger('cursor');
            $t->timestamps();
        });
        Schema::create('push_deliveries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('device_id')->constrained('push_devices')->cascadeOnDelete();
            $t->unsignedBigInteger('notification_id');
            $t->foreign('notification_id')->references('IdNotification')->on('inbox')->cascadeOnDelete();
            $t->unique(['device_id','notification_id']);
            $t->string('state',20)->index();
            $t->string('ticket')->nullable();
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('next_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_deliveries');
        Schema::dropIfExists('push_devices');
        Schema::dropIfExists('push_preferences');
    }
};
