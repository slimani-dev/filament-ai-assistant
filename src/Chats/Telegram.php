<?php

namespace Slimani\AiAssistant\Chats;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/** The bot of a panel (or of a tenant) at Telegram. Its token is part of every address: no error may show one. */
class Telegram
{
    private const string API = 'https://api.telegram.org';

    /** Telegram refuses messages over 4096 characters. */
    private const int MAX_LENGTH = 3500;

    public function __construct(#[\SensitiveParameter] private readonly string $token) {}

    /** @param  list<array{text: string, data: string}>  $buttons  under the last part */
    public function send(string $chat, string $text, array $buttons = []): void
    {
        $parts = self::parts($text);

        foreach ($parts as $index => $part) {
            $message = array_filter([
                'chat_id' => $chat,
                'link_preview_options' => ['is_disabled' => true],
                'reply_markup' => $buttons !== [] && $index === array_key_last($parts)
                    ? ['inline_keyboard' => [array_map(fn (array $button): array => ['text' => $button['text'], 'callback_data' => $button['data']], $buttons)]] : null,
            ]);

            // Half-open Markdown is refused: then it goes as plain text.
            if (! $this->call('sendMessage', [...$message, 'text' => self::html($part), 'parse_mode' => 'HTML'])->json('ok')) {
                $this->ask('sendMessage', [...$message, 'text' => $part]);
            }
        }
    }

    public function typing(string $chat): void
    {
        $this->call('sendChatAction', ['chat_id' => $chat, 'action' => 'typing'], 5);
    }

    /** Stops the spinner of the button that was pressed, and takes the buttons away. */
    public function closeButtons(string $chat, string $pressed, ?int $message, string $notice): void
    {
        $this->call('answerCallbackQuery', ['callback_query_id' => $pressed, 'text' => $notice]);
        $message === null || $this->call('editMessageReplyMarkup', ['chat_id' => $chat, 'message_id' => $message]);
    }

    public function download(string $file): string
    {
        $path = (string) ($this->ask('getFile', ['file_id' => $file])['file_path'] ?? '');

        try {
            return Http::timeout(60)->get(self::API."/file/bot{$this->token}/{$path}")->throw()->body();
        } catch (ConnectionException|RequestException) {
            throw new RuntimeException('Telegram did not give the file.');
        }
    }

    /** @return string the name of the bot; throws when Telegram does not know the token */
    public function username(): string
    {
        return (string) ($this->ask('getMe')['username'] ?? '');
    }

    /** From now on Telegram sends the messages to this address. A bot has one: it is not taken from another site. */
    public function connect(string $url, #[\SensitiveParameter] string $secret): void
    {
        if (! str_starts_with($url, 'https://')) {
            throw new RuntimeException(__('Telegram needs a site with https.'));
        }

        $now = (string) ($this->ask('getWebhookInfo')['url'] ?? '');

        if ($now !== '' && $now !== $url) {
            throw new RuntimeException(__('This bot already works for :site. Make another one with @BotFather, or turn it off there first.', ['site' => parse_url($now, PHP_URL_HOST)]));
        }

        $this->ask('setWebhook', ['url' => $url, 'secret_token' => $secret, 'allowed_updates' => ['message', 'callback_query'], 'drop_pending_updates' => $now === '']);
        $this->call('setMyCommands', ['commands' => [
            ['command' => 'new', 'description' => 'New conversation'], ['command' => 'stop', 'description' => 'Disconnect this account'],
        ]]);
    }

    public function disconnect(string $url): void
    {
        ($this->ask('getWebhookInfo')['url'] ?? '') === $url && $this->ask('deleteWebhook');
    }

    /** @return ?string what Telegram says is wrong with our address in the last hour */
    public function problem(string $url): ?string
    {
        $info = $this->ask('getWebhookInfo');

        return match (true) {
            ($info['url'] ?? '') !== $url => __('The bot does not send its messages here. Save again to connect it.'),
            ($info['last_error_date'] ?? 0) > now()->subHour()->getTimestamp() => (string) ($info['last_error_message'] ?? ''),
            default => null,
        };
    }

    /** At the end of a line when there is one near. @return list<string> */
    private static function parts(string $text): array
    {
        $parts = [];

        while (mb_strlen($text) > self::MAX_LENGTH) {
            $cut = mb_strrpos(mb_substr($text, 0, self::MAX_LENGTH), "\n");
            $cut = $cut === false || $cut < self::MAX_LENGTH / 2 ? self::MAX_LENGTH : $cut;
            $parts[] = mb_substr($text, 0, $cut);
            $text = ltrim(mb_substr($text, $cut), "\n");
        }

        return [...$parts, $text];
    }

    /** The few Markdown marks an answer uses. */
    private static function html(string $markdown): string
    {
        return (string) Str::of(e($markdown, false))
            ->replaceMatches('/^#{1,6}\s+(.+)$/m', '<b>$1</b>')
            ->replaceMatches('/\*\*(.+?)\*\*/s', '<b>$1</b>')
            ->replaceMatches('/`([^`\n]+)`/', '<code>$1</code>')
            ->replaceMatches('~\[([^\]\n]+)\]\((https?://[^\s)]+)\)~', '<a href="$2">$1</a>')
            ->replaceMatches('/^[*-]\s+/m', '• ');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function ask(string $method, array $data = []): array
    {
        $answer = $this->call($method, $data);

        if (! $answer->json('ok')) {
            throw new RuntimeException('Telegram: '.$answer->json('description', 'no answer'));
        }

        return is_array($answer->json('result')) ? $answer->json('result') : [];
    }

    /** @param  array<string, mixed>  $data */
    private function call(string $method, array $data = [], int $seconds = 20): Response
    {
        try {
            return Http::timeout($seconds)->connectTimeout(5)->asJson()->post(self::API."/bot{$this->token}/{$method}", $data);
        } catch (ConnectionException) {
            // Its own message has the address, and the token in it.
            throw new RuntimeException('Telegram does not answer.');
        }
    }
}
