<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('agences', function (Blueprint $t) {
            $t->string('presentation_publique',400)->nullable();
            $t->boolean('logo_public')->default(false);
        });
        Schema::create('agences_favorites', function (Blueprint $t) {
            $t->foreignId('traveller_id')->constrained('travellers')->cascadeOnDelete();
            $t->foreignId('Idagence')->constrained('agences','Idagence')->cascadeOnDelete();
            $t->primary(['traveller_id','Idagence']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agences_favorites');
        Schema::table('agences',fn (Blueprint $t)=>$t->dropColumn(['presentation_publique','logo_public']));
    }
};
