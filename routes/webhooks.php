<?php

use Illuminate\Support\Facades\Route;
use Slimani\AiAssistant\Http\TelegramWebhook;

// Without the web group: Telegram has no session, it proves itself with a secret.
Route::post('filament-ai-assistant/telegram/{bot}', TelegramWebhook::class)->whereNumber('bot')->name('filament-ai-assistant.telegram');
