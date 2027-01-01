<?php

namespace Slimani\AiAssistant\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Slimani\AiAssistant\Chats\Chats;
use Slimani\AiAssistant\Jobs\ReadTelegram;
use Slimani\AiAssistant\Models\AssistantSettings;

/** What people write to the bot. Telegram proves itself with the secret it was given; the work is done in the queue. */
class TelegramWebhook
{
    public function __invoke(Request $request, int $bot): Response
    {
        $settings = AssistantSettings::query()->find($bot);
        $secret = (string) ($settings->data['telegram']['secret'] ?? '');

        abort_unless($settings !== null && $secret !== '' && hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')) && Chats::telegram($settings) !== null, 404);

        $message = $request->input('callback_query.message') ?? $request->input('message');
        $from = $request->input('callback_query.from') ?? $request->input('message.from');

        // Nobody else can read along: no groups. Telegram repeats a message until it gets this answer.
        if (is_array($message) && ($message['chat']['type'] ?? null) === 'private' && ($from['id'] ?? null) === ($message['chat']['id'] ?? false)
            && Cache::add("filament-ai-assistant.telegram.{$bot}.{$request->integer('update_id')}", true, now()->addDay())) {
            ReadTelegram::dispatch($bot, $request->only(['message', 'callback_query']));
        }

        return response()->noContent(200);
    }
}
