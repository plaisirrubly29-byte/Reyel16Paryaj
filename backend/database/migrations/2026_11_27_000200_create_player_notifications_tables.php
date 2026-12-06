<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * V2-E04 : messagerie du joueur (une notification par événement) et canaux choisis par type.
 * Ajout seul : aucune table existante n'est modifiée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('player_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 30); // App\Modules\Notifications\Enums\NotificationType
            $table->string('title', 120);
            $table->string('body', 500);
            $table->string('link_type', 20)->nullable(); // bet, lottery_ticket, payment, kyc, complaint
            $table->string('link_id', 64)->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at');

            $table->index(['user_id', 'id']);
            $table->index(['user_id', 'read_at']);
            $table->index('created_at'); // suppression après notifications.retention_days
        });

        // Une ligne seulement quand le joueur change un réglage ; sinon, valeurs par défaut (NotificationType).
        Schema::create('notification_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 30);
            $table->boolean('email');
            $table->boolean('sms');
            $table->timestamps();

            $table->unique(['user_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_preferences');
        Schema::dropIfExists('player_notifications');
    }
};
