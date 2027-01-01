<?php

namespace Slimani\AiAssistant;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** A tab of your own in the settings of the chat, for those who manage them. You keep what is entered. */
abstract class SettingsTab
{
    abstract public function label(): string;

    /** @return array<int, mixed> Filament fields; their names are the keys of fill() and save() */
    abstract public function fields(): array;

    /** @return array<string, mixed> what the fields show. Never a key: what is here goes to the browser */
    abstract public function fill(): array;

    /**
     * Called before the rest is saved.
     *
     * @param  array<string, mixed>  $data
     */
    abstract public function save(array $data): void;

    public function isVisible(): bool
    {
        return true;
    }

    public function name(): string
    {
        return Str::snake(class_basename($this));
    }

    /** Nothing is saved, and the message is under the field. */
    protected function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages(["data.tabs.{$this->name()}.{$field}" => $message]);
    }
}
