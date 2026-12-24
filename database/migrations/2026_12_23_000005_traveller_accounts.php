<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('travellers', function (Blueprint $t) {
            $t->id();
            $t->string('nom',100);
            $t->string('email')->unique();
            $t->string('telephone',20);
            $t->string('password');
            $t->timestamps();
        });
        Schema::table('passagers', function (Blueprint $t) {
            $t->foreignId('traveller_id')->nullable()->constrained();
            $t->string('booking_key',64)->nullable();
            $t->unique(['traveller_id','booking_key']);
        });
    }

    public function down(): void
    {
        Schema::table('passagers', function (Blueprint $t) {
            $t->dropUnique(['traveller_id','booking_key']);
            $t->dropConstrainedForeignId('traveller_id');
            $t->dropColumn('booking_key');
        });
        Schema::dropIfExists('travellers');
    }
};
