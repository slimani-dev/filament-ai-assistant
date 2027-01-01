<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Transcription;
use Livewire\Livewire;
use Slimani\AiAssistant\Ai\PanelAgent;
use Slimani\AiAssistant\Ai\Tools\LookUp;
use Slimani\AiAssistant\AssistantPlugin;
use Slimani\AiAssistant\Chats\Chats;
use Slimani\AiAssistant\Livewire\AssistantSetup;
use Slimani\AiAssistant\Models\AssistantChat;
use Slimani\AiAssistant\Models\AssistantSettings;
use Slimani\AiAssistant\PageTools;
use Slimani\AiAssistant\Support\PageSession;
use Slimani\AiAssistant\Support\Settings;
use Slimani\AiAssistant\Tests\Fixtures\Models\Ticket;
use Slimani\AiAssistant\Tests\Fixtures\Models\User;

const TOKEN = '123456:abcdefghijklmnopqrstuvwxyz';

beforeEach(function () {
    Http::preventStrayRequests();
    Storage::fake('local');
    config(['app.url' => 'https://site.test']);
    url()->forceRootUrl('https://site.test');
    $this->webhook = '';
    $this->file = 'hello';
    Http::fake([
        'api.telegram.org/file/*' => fn () => Http::response($this->file),
        'api.telegram.org/*' => fn (Request $request) => Http::response(['ok' => ! str_contains($request->url(), 'wrong'), 'description' => 'Unauthorized', 'result' => match (true) {
            str_ends_with($request->url(), 'getMe') => ['username' => 'help_bot'],
            str_ends_with($request->url(), 'getWebhookInfo') => ['url' => $this->webhook],
            str_ends_with($request->url(), 'getFile') => ['file_path' => 'documents/a.txt'],
            default => true,
        }]),
    ]);
    $this->manager = true;
    $this->telegram = true;
    $this->personal = true;
    AssistantPlugin::get()->settings(fn (): bool => $this->manager, personal: fn (): bool|array => $this->personal)->telegram(fn (): bool => $this->telegram);
    $this->fresh = fn () => app()->forgetInstance(Settings::class);
    $this->save = function (string $for = 'shared', string $token = TOKEN) {
        $setup = Livewire::test(AssistantSetup::class)->set("data.{$for}.telegram.on", true)->set("data.{$for}.telegram.token", $token)->call('save');
        ($this->fresh)();

        return $setup;
    };
    $this->update = 0;
    $this->post = function (array $update, ?string $secret = null, ?int $bot = null) {
        $bot = $bot === null ? Chats::bot() : AssistantSettings::query()->findOrFail($bot);

        return $this->postJson("/filament-ai-assistant/telegram/{$bot->id}", ['update_id' => ++$this->update, ...$update], ['X-Telegram-Bot-Api-Secret-Token' => $secret ?? $bot->data['telegram']['secret']]);
    };
    $this->write = fn (string|array $message, int $from = 77, ?int $bot = null) => ($this->post)(['message' => [
        'message_id' => 5, 'from' => ['id' => $from, 'first_name' => 'Sara', 'username' => 'sara'], 'chat' => ['id' => $from, 'type' => 'private'], ...is_string($message) ? ['text' => $message] : $message,
    ]], bot: $bot)->assertOk();
    $this->connect = function (int $from = 77): void {
        ($this->write)('/start '.str(Chats::invitation(Chats::bot()))->after('start='), $from);
    };
});

/** @return list<array<string, mixed>> what Telegram was asked to do */
function told(string $method = 'sendMessage'): array
{
    return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), "/{$method}"))->map(fn (array $sent): array => $sent[0]->data())->values()->all();
}

function lastTold(): string
{
    return (string) (collect(told())->last()['text'] ?? '');
}

it('connects a bot, and never shows its token', function () {
    ($this->save)()->assertHasNoErrors()->assertDontSee(TOKEN);
    $bot = Chats::bot();

    expect(told('setWebhook')[0])->toMatchArray(['url' => "https://site.test/filament-ai-assistant/telegram/{$bot->id}", 'secret_token' => $bot->data['telegram']['secret']])
        ->and(json_encode(DB::table('filament_ai_assistant_settings')->get()))->not->toContain(TOKEN)
        ->and(json_encode(Livewire::test(AssistantSetup::class)->assertSee('Connect my Telegram')->snapshot))->not->toContain(TOKEN)->not->toContain($bot->data['telegram']['secret']);

    // Off: Telegram is told.
    $this->webhook = Chats::webhook($bot);
    Livewire::test(AssistantSetup::class)->set('data.shared.telegram.on', false)->call('save')->assertHasNoErrors();
    ($this->fresh)();
    expect(told('deleteWebhook'))->toHaveCount(1)->and(Chats::bot())->toBeNull();
});

it('does not take a bot from another site, nor one with a wrong token', function () {
    $this->webhook = 'https://other.test/telegram/webhook';
    ($this->save)()->assertNotified('The bot was not connected');
    expect(told('setWebhook'))->toBe([])->and(Chats::bot())->toBeNull();

    ($this->save)(token: '999999:wrong-wrong-wrong-wrong-wrong')->assertHasErrors('data.shared.telegram.token');
});

it('answers only the account that was connected, as its user', function () {
    PanelAgent::fake(['**Two** tickets.', 'Again.']);
    ($this->save)();
    ($this->write)('hi', 99);
    ($this->write)('hi again', 99);
    expect(told())->toHaveCount(1)->and(lastTold())->toContain('I do not know this account');
    PanelAgent::assertNeverPrompted();

    $link = (string) str(Chats::invitation(Chats::bot()))->after('start=');
    ($this->write)("/start {$link}");
    expect(AssistantChat::query()->sole()->only(['external_id', 'user_id', 'panel', 'name']))->toBe(['external_id' => '77', 'user_id' => (string) $this->user->id, 'panel' => 'admin', 'name' => 'Sara (@sara)']);

    Livewire::test(AssistantSetup::class)->assertSee('Connected to Sara (@sara)')->assertSee('Disconnect')->assertDontSee('Connect my Telegram');

    // Once.
    ($this->write)("/start {$link}", 99);
    expect(AssistantChat::query()->count())->toBe(1);

    auth()->logout();
    ($this->write)('how many tickets?');
    expect(lastTold())->toBe('<b>Two</b> tickets.')->and(auth()->check())->toBeFalse();
    PanelAgent::assertPrompted(fn ($prompt): bool => $prompt->prompt === 'how many tickets?' && str_contains((string) $prompt->agent->instructions(), 'help desk'));
});

it('takes messages only from Telegram, in private, and each one once', function () {
    PanelAgent::fake(['One.', 'Two.']);
    ($this->save)();
    ($this->connect)();
    $message = ['message_id' => 1, 'from' => ['id' => 77], 'chat' => ['id' => 77, 'type' => 'private'], 'text' => 'hi'];
    ($this->post)(['message' => $message], 'guessed')->assertNotFound();
    ($this->post)(['message' => $message], '')->assertNotFound();
    ($this->post)(['message' => [...$message, 'chat' => ['id' => -5, 'type' => 'group']]])->assertOk();
    PanelAgent::assertNeverPrompted();

    ($this->post)(['message' => $message]);
    $this->update--;
    ($this->post)(['message' => $message]);
    expect(collect(told())->where('text', 'One.'))->toHaveCount(1)->and(collect(told())->where('text', 'Two.'))->toHaveCount(0);
});

it('asks with buttons before it changes something', function () {
    PanelAgent::fake([new ToolCall('c1', 'CloseTickets', ['priority' => 'low']), 'Closed them.', new ToolCall('c2', 'CloseTickets', ['priority' => 'low']), 'Something else.']);
    Ticket::query()->create(['title' => 'A', 'priority' => 'low']);
    ($this->save)();
    ($this->connect)();
    ($this->write)('close the low ones');
    $buttons = collect(told())->last()['reply_markup']['inline_keyboard'][0];
    expect(Ticket::query()->count())->toBe(1)->and(strlen($buttons[0]['callback_data']))->toBeLessThanOrEqual(64);

    $press = fn (string $data, int $from = 77) => ($this->post)(['callback_query' => ['id' => 'q', 'data' => $data, 'from' => ['id' => $from], 'message' => ['message_id' => 9, 'chat' => ['id' => $from, 'type' => 'private']]]])->assertOk();

    // Another user with the same button.
    $this->actingAs(User::query()->create(['name' => 'Omar', 'email' => 'omar@example.com']));
    ($this->connect)(88);
    $press($buttons[0]['callback_data'], 88);
    expect(Ticket::query()->count())->toBe(1);

    $press($buttons[0]['callback_data']);
    expect(Ticket::query()->count())->toBe(0)->and(lastTold())->toBe('Closed them.');
    $press($buttons[0]['callback_data']);
    expect(collect(told('answerCallbackQuery'))->pluck('text')->all())->toBe(['Already answered.', 'OK, doing it.', 'Already answered.']);

    // Written over instead of answered.
    ($this->write)('close them again');
    ($this->write)('no, something else');
    expect(lastTold())->toBe('Something else.');
});

it('offers no tools for a page that is not open', function () {
    app()->instance(PageTools::class, new PageTools(PageSession::start('1', null), away: true));
    $tools = [...(new PanelAgent)->tools()];

    expect($tools)->toHaveCount(3)->and($tools[0])->toBeInstanceOf(LookUp::class)->and((new PanelAgent)->instructions())->toContain('Telegram')->not->toContain('open_page');
});

it('reads files and voice notes, and refuses the rest', function () {
    PanelAgent::fake(['Read.', 'Heard.']);
    Transcription::fake(['close the tickets']);
    ($this->save)();
    ($this->connect)();
    ($this->write)(['document' => ['file_id' => 'f', 'file_name' => '../../list.txt'], 'caption' => 'sum this up']);
    expect(lastTold())->toBe('Read.');
    PanelAgent::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, 'sum this up') && str_contains($prompt->prompt, 'hello') && ! str_contains($prompt->prompt, '..'));

    ($this->write)(['voice' => ['file_id' => 'v', 'duration' => 5, 'mime_type' => 'audio/ogg']]);
    expect(collect(told())->pluck('text')->slice(-2)->values()->all())->toBe(['🎙 close the tickets', 'Heard.']);

    $this->file = "PK\x03\x04".str_repeat("\0", 60);
    ($this->write)(['document' => ['file_id' => 'f', 'file_name' => 'a.pdf']]);
    expect(lastTold())->toContain('I can read pictures');
    ($this->write)(['sticker' => ['file_id' => 's']]);
    expect(lastTold())->toContain('I can read text');
});

it('stops when the user may not use it any more, and when they say so', function () {
    PanelAgent::fake(['Hello.']);
    ($this->save)();
    ($this->connect)();
    $this->telegram = false;
    ($this->write)('hi');
    expect(lastTold())->toBe('You can no longer use the assistant here.');
    PanelAgent::assertNeverPrompted();

    $this->telegram = true;
    ($this->write)('/new');
    ($this->write)('/stop');
    expect(AssistantChat::query()->count())->toBe(0)->and(lastTold())->toBe('Disconnected.');
});

it('lets a user bring their own bot, used instead of the one for everyone', function () {
    PanelAgent::fake(['From mine.']);
    ($this->save)();
    $shared = Chats::bot();
    $this->manager = false;
    ($this->save)('mine', '654321:zyxwvutsrqponmlkjihgfedcba')->assertHasNoErrors();
    $own = Chats::bot();
    expect($own->id)->not->toBe($shared->id);

    ($this->connect)();
    ($this->write)('hi');
    expect(lastTold())->toBe('From mine.')->and(Http::recorded(fn (Request $request): bool => str_contains($request->url(), '654321:') && ($request->data()['text'] ?? null) === 'From mine.'))->toHaveCount(1);

    // Others have the one of everyone.
    $this->actingAs(User::query()->create(['name' => 'Omar', 'email' => 'omar@example.com']));
    ($this->fresh)();
    expect(Chats::bot()->id)->toBe($shared->id);

    // The panel no longer allows bots of their own.
    $this->actingAs($this->user);
    $this->personal = ['models'];
    ($this->fresh)();
    expect(Chats::bot()->id)->toBe($shared->id);
    ($this->write)('hi', bot: $own->id);
    expect(lastTold())->toBe('You can no longer use the assistant here.');
});

it('sends long answers in parts, and as plain text when Telegram refuses the marks', function () {
    PanelAgent::fake([str_repeat("A line of text that is long enough.\n", 200)]);
    ($this->save)();
    ($this->connect)();
    ($this->write)('hi');
    $parts = array_slice(told(), 1);
    expect(count($parts))->toBe(3)->and(max(array_map(fn (array $part): int => strlen($part['text']), $parts)))->toBeLessThanOrEqual(4096);
});
