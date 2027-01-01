<?php

namespace Slimani\AiAssistant\Jobs;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Slimani\AiAssistant\AssistantPlugin;
use Slimani\AiAssistant\Chats\Chats;
use Slimani\AiAssistant\Chats\Telegram;
use Slimani\AiAssistant\Engines\AiEngine;
use Slimani\AiAssistant\Livewire\AssistantPanel;
use Slimani\AiAssistant\Models\AssistantChat;
use Slimani\AiAssistant\Models\AssistantSettings;
use Slimani\AiAssistant\Support\ActingUser;
use Slimani\AiAssistant\Support\Answer;
use Slimani\AiAssistant\Support\Attachments;
use Slimani\AiAssistant\Support\Hearing;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** One message to the bot, or one press of a button: finds who it is and asks the assistant as that user. */
class ReadTelegram implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    private const int VOICE_SECONDS = 300;

    public int $tries = 1;

    public int $timeout = 85;

    /** @param  array<string, mixed>  $update */
    public function __construct(public int $bot, public array $update)
    {
        $this->onConnection(config('filament-ai-assistant.queue.connection') ?: null);
        $this->onQueue(config('filament-ai-assistant.queue.queue') ?: null);
    }

    public function handle(): void
    {
        $settings = AssistantSettings::query()->find($this->bot);
        $telegram = $settings === null ? null : Chats::telegram($settings);

        if ($settings === null || $telegram === null) {
            return;
        }

        $from = $this->update['callback_query']['from'] ?? $this->update['message']['from'] ?? [];
        $account = (string) ($from['id'] ?? '');
        $text = trim((string) ($this->update['message']['text'] ?? ''));

        if (preg_match('~^/start (\w+)$~', $text, $code) === 1) {
            $chat = Chats::accept($settings, $code[1], $account, trim(($from['first_name'] ?? '').' '.($from['last_name'] ?? '')).(isset($from['username']) ? " (@{$from['username']})" : ''));
            $chat === null
                ? $this->stranger($telegram, $account, __('This link is no longer valid. Make a new one in the settings of the assistant.'))
                : $this->as($chat, $telegram, fn () => $telegram->send($account, __('Connected. Write to me here, as in the panel of :app. /new starts a new conversation, /stop disconnects this account.', ['app' => config('app.name')])));

            return;
        }

        $chat = AssistantChat::query()->where(['settings_id' => $this->bot, 'channel' => 'telegram', 'external_id' => $account])->first();

        if ($chat === null) {
            $this->stranger($telegram, $account, __('I do not know this account. Connect it in the settings of the assistant in the panel.'));

            return;
        }

        $this->as($chat, $telegram, fn () => isset($this->update['callback_query']) ? $this->decide($chat, $telegram) : $this->answer($chat, $telegram, $text));
    }

    /** Told once in a while, so that nobody can make the bot talk. */
    private function stranger(Telegram $telegram, string $account, string $text): void
    {
        Cache::add("filament-ai-assistant.stranger.{$this->bot}.{$account}", true, now()->addMinutes(5)) && $telegram->send($account, $text);
    }

    /** With the permissions of the user, as they are now. */
    private function as(AssistantChat $chat, Telegram $telegram, callable $work): void
    {
        $user = $chat->user;

        if (! $user instanceof Authenticatable) {
            $chat->delete();

            return;
        }

        try {
            ActingUser::run($chat->panel, $user, $chat->tenant, $chat->locale, function () use ($work, $chat): void {
                abort_unless(AssistantPlugin::get()->allowsTelegram() && $chat->settings !== null && Chats::mayUse($chat->settings), 403);
                $work();
            });
        } catch (HttpExceptionInterface) {
            $telegram->send($chat->external_id, __('You can no longer use the assistant here.'));
        } catch (Throwable $exception) {
            report($exception);
            rescue(fn () => $telegram->send($chat->external_id, __('Something went wrong and I could not finish. Check what was saved before asking again.')));
        }
    }

    private function decide(AssistantChat $chat, Telegram $telegram): void
    {
        [$choice, $token] = array_pad(explode(':', (string) ($this->update['callback_query']['data'] ?? ''), 2), 2, '');
        $open = in_array($choice, ['yes', 'no'], true) && Answer::find($token, AiEngine::owner())?->is(Answer::ASKING) === true;

        $telegram->closeButtons($chat->external_id, (string) $this->update['callback_query']['id'], $this->update['callback_query']['message']['message_id'] ?? null, match (true) {
            ! $open => __('Already answered.'),
            $choice === 'yes' => __('OK, doing it.'),
            default => __('OK, cancelled.'),
        });

        $open && (new AiEngine)->decide($token, $choice === 'yes');
    }

    private function answer(AssistantChat $chat, Telegram $telegram, string $text): void
    {
        $message = $this->update['message'];

        if ($text === '/stop') {
            $chat->delete();
            $telegram->send($chat->external_id, __('Disconnected.'));

            return;
        }

        if (in_array($text, ['/new', '/start'], true)) {
            (new AiEngine)->delete($chat->conversation);
            $chat->update(['conversation' => (string) Str::ulid()]);
            $telegram->send($chat->external_id, __('New conversation. What do you need?'));

            return;
        }

        $telegram->typing($chat->external_id);
        $voice = $message['voice'] ?? $message['audio'] ?? null;

        if (is_array($voice)) {
            $text = ($voice['duration'] ?? 0) > self::VOICE_SECONDS ? null : Hearing::write($telegram->download((string) $voice['file_id']), (string) ($voice['mime_type'] ?? 'audio/ogg'));

            if (blank($text)) {
                $telegram->send($chat->external_id, $text === null ? __('I cannot listen to this recording. Write it, please.') : __('I could not hear anything in this recording.'));

                return;
            }

            $telegram->send($chat->external_id, "🎙 {$text}");
        }

        $sent = $message['document'] ?? Arr::last($message['photo'] ?? []);
        $files = [];

        if (is_array($sent)) {
            $contents = ($sent['file_size'] ?? 0) > AssistantPanel::MAX_KILOBYTES * 1024 ? '' : $telegram->download((string) $sent['file_id']);
            $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);

            if ($contents === '' || ! in_array($mime, AssistantPanel::FILES, true)) {
                $telegram->send($chat->external_id, __('I can read pictures, PDF and text files: at most :count, up to :size MB each.', ['count' => 1, 'size' => AssistantPanel::MAX_KILOBYTES / 1024]));

                return;
            }

            $files[] = Attachments::keep($contents, (string) ($sent['file_name'] ?? 'photo.jpg'), $mime);
            $text = trim((string) ($message['caption'] ?? ''));
        }

        if ($text === '' && $files === []) {
            $telegram->send($chat->external_id, __('I can read text, voice notes, pictures and files.'));

            return;
        }

        $refused = (new AiEngine)->askFrom($chat, $text, $files);
        $refused === null || $telegram->send($chat->external_id, $refused);
    }
}
