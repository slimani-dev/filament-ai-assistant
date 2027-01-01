<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('filament_ai_assistant_settings', function (Blueprint $table): void {
            $table->id();
            // A panel, a tenant of it, or one user.
            $table->string('scope')->unique();
            $table->longText('data');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('filament_ai_assistant_settings');
    }
};
