<?php

namespace Slimani\AiAssistant\Tests\Fixtures;

use Filament\Forms\Components\TextInput;
use Slimani\AiAssistant\SettingsTab;

class SignatureTab extends SettingsTab
{
    /** @var array<string, mixed>|null */
    public static ?array $saved = null;

    public function label(): string
    {
        return 'Signature';
    }

    public function fields(): array
    {
        return [TextInput::make('text')];
    }

    public function fill(): array
    {
        return ['text' => 'Regards'];
    }

    public function save(array $data): void
    {
        $data['text'] === 'bad' ? $this->refuse('text', 'Not this.') : self::$saved = $data;
    }
}
