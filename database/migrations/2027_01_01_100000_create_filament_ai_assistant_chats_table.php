<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('filament_ai_assistant_chats', function (Blueprint $table): void {
            $table->id();
            // The settings that hold the bot: of a panel, or a tenant of it.
            $table->foreignId('settings_id')->constrained('filament_ai_assistant_settings')->cascadeOnDelete();
            $table->string('channel', 20);
            // The account there, and who it is here.
            $table->string('external_id', 64);
            $table->string('name')->nullable();
            $table->string('user_type');
            $table->string('user_id', 64);
            $table->string('panel', 100);
            $table->string('tenant_type')->nullable();
            $table->string('tenant_id', 64)->nullable();
            $table->string('locale', 20);
            $table->string('conversation', 40);
            $table->timestamps();
            $table->unique(['settings_id', 'channel', 'external_id'], 'filament_ai_assistant_chats_account');
            $table->index(['user_type', 'user_id'], 'filament_ai_assistant_chats_user');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('filament_ai_assistant_chats');
    }
};
