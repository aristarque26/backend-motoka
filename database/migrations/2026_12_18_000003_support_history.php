<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('tickets_supps', function (Blueprint $table) {
            $table->text('message')->change();
            $table->text('resolution')->nullable()->change();
            $table->unsignedBigInteger('Idagence')->nullable();
            $table->unsignedBigInteger('Idsuccursale')->nullable();
            $table->foreignId('responsable_id')->nullable()->constrained('users')->nullOnDelete();
            $table->index(['Idagence', 'Idsuccursale', 'statut_ENUM'], 'support_scope');
        });
        DB::table('tickets_supps')->eachById(function ($ticket) {
            $user = DB::table('users')->find($ticket->Idutilisateur);
            if ($user) {
                DB::table('tickets_supps')->where('IdTicketSupp', $ticket->IdTicketSupp)
                    ->update(['Idagence'=>$user->Idagence, 'Idsuccursale'=>$user->Idsuccursale]);
            }
        }, 100, 'IdTicketSupp');
        Schema::create('support_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets_supps', 'IdTicketSupp');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('auteur');
            $table->text('contenu');
            $table->boolean('evenement');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_messages');
        Schema::table('tickets_supps', function (Blueprint $table) {
            $table->dropIndex('support_scope');
            $table->dropConstrainedForeignId('responsable_id');
            $table->dropColumn(['Idagence', 'Idsuccursale']);
            $table->string('message', 50)->change();
            $table->string('resolution', 50)->nullable()->change();
        });
    }
};
