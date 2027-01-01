<?php

namespace Slimani\AiAssistant\Chats;

use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Slimani\AiAssistant\AssistantPlugin;
use Slimani\AiAssistant\Engines\AiEngine;
use Slimani\AiAssistant\Models\AssistantChat;
use Slimani\AiAssistant\Models\AssistantSettings;
use Slimani\AiAssistant\SettingsPart;
use Slimani\AiAssistant\Support\Answer;
use Slimani\AiAssistant\Support\Settings;

/** Who talks to the assistant from Telegram, and the way back to them. */
class Chats
{
    private const int MINUTES = 10;

    /** The settings with the bot for the signed in user: their own, else the one for everyone. */
    public static function bot(): ?AssistantSettings
    {
        return collect(self::records())->first(fn (AssistantSettings $settings): bool => self::telegram($settings) !== null);
    }

    /** The user may still use the bot they write to: a connected account outlives a change of permissions. */
    public static function mayUse(AssistantSettings $settings): bool
    {
        return collect(self::records())->contains(fn (AssistantSettings $one): bool => $one->is($settings));
    }

    /** @return list<AssistantSettings> */
    private static function records(): array
    {
        return array_values(array_filter([AssistantPlugin::get()->allowsPersonal(SettingsPart::Telegram) ? app(Settings::class)->personalRecord() : null, app(Settings::class)->sharedRecord()]));
    }

    public static function telegram(AssistantSettings $settings): ?Telegram
    {
        $telegram = $settings->data['telegram'] ?? [];

        return ($telegram['on'] ?? false) && filled($telegram['token'] ?? null) ? new Telegram($telegram['token']) : null;
    }

    public static function webhook(AssistantSettings $settings): string
    {
        $url = route('filament-ai-assistant.telegram', ['bot' => $settings->id]);

        // Behind a proxy that Laravel was not told to trust, every address starts with http.
        return str_starts_with((string) config('app.url'), 'https://') ? Str::replaceStart('http://', 'https://', $url) : $url;
    }

    /** An address that connects the Telegram account of whoever opens it to the user who is signed in, once. */
    public static function invitation(AssistantSettings $bot): string
    {
        $user = Filament::auth()->user();
        $tenant = Filament::getTenant();
        $code = Str::random(40);

        abort_unless($user instanceof Model, 403);
        Cache::put(self::codeKey($code), [
            'settings_id' => $bot->id, 'channel' => 'telegram', 'user_type' => $user->getMorphClass(), 'user_id' => (string) $user->getKey(),
            'panel' => Filament::getCurrentOrDefaultPanel()->getId(), 'tenant_type' => $tenant?->getMorphClass(), 'tenant_id' => $tenant === null ? null : (string) $tenant->getKey(),
            'locale' => app()->getLocale(),
        ], now()->addMinutes(self::MINUTES));

        return 'https://t.me/'.$bot->data['telegram']['username'].'?start='.$code;
    }

    public static function accept(AssistantSettings $bot, string $code, string $account, string $name): ?AssistantChat
    {
        $invited = preg_match('/^\w{40}$/', $code) === 1 ? Cache::pull(self::codeKey($code)) : null;

        if (! is_array($invited) || $invited['settings_id'] !== $bot->id) {
            return null;
        }

        // One account there for one user here: the last one connected.
        AssistantChat::query()->where(['settings_id' => $bot->id, 'channel' => 'telegram', 'user_type' => $invited['user_type'], 'user_id' => $invited['user_id'], 'panel' => $invited['panel']])->delete();

        return AssistantChat::query()->updateOrCreate(
            ['settings_id' => $bot->id, 'channel' => 'telegram', 'external_id' => $account],
            [...$invited, 'name' => Str::limit($name, 100, ''), 'conversation' => (string) Str::ulid()],
        );
    }

    /** The account the signed in user connected to this bot. */
    public static function mine(AssistantSettings $bot): ?AssistantChat
    {
        $user = Filament::auth()->user();

        return ! $user instanceof Model ? null : AssistantChat::query()->where('settings_id', $bot->id)->where('panel', Filament::getCurrentOrDefaultPanel()->getId())
            ->where('user_type', $user->getMorphClass())->where('user_id', (string) $user->getKey())
            ->when(Filament::getTenant(), fn (Builder $query, Model $tenant): Builder => $query->where('tenant_id', (string) $tenant->getKey()))->first();
    }

    /** Sends an answer to where it was asked. Nothing for one that was asked in the panel. */
    public static function deliver(Answer $answer): void
    {
        $chat = $answer->get('chat') === null ? null : AssistantChat::query()->with('settings')->find($answer->get('chat'));
        $telegram = $chat?->settings === null ? null : self::telegram($chat->settings);

        if ($chat === null || $telegram === null) {
            return;
        }

        $asks = $answer->is(Answer::ASKING);
        $sources = collect($answer->get('sources') ?? [])->take(5)->map(fn (array $source): string => '- '.Str::limit((string) ($source['title'] ?? ''), 80).' '.$source['url'])->implode("\n");

        // It was written: that it does not arrive is no reason to write it again.
        rescue(fn () => $telegram->send($chat->external_id, implode("\n\n", array_filter([
            $answer->get('text'),
            $answer->get('missed_web') ? '_'.__('Could not reach the web').'_' : null,
            $asks ? AiEngine::describe($answer->get('approvals') ?? []) : null,
            $sources === '' ? null : '**'.__('Sources')."**\n{$sources}",
        ])), $asks ? [
            ['text' => '✅ '.__('Yes, do it'), 'data' => "yes:{$answer->token}"], ['text' => '✖️ '.__('No'), 'data' => "no:{$answer->token}"],
        ] : []));
    }

    private static function codeKey(string $code): string
    {
        return 'filament-ai-assistant.connect.'.hash('sha256', $code);
    }
}
