<?php

namespace Slimani\AiAssistant;

/** What users can have of their own in the settings of the chat. */
enum SettingsPart: string
{
    case Models = 'models';
    case Web = 'web';
    case Mcp = 'mcp';
    case Skills = 'skills';
    case Instructions = 'instructions';
    case Telegram = 'telegram';

    /** What is kept for it. */
    public function key(): string
    {
        return match ($this) {
            self::Web => 'tavily_key',
            self::Mcp => 'servers',
            default => $this->value,
        };
    }
}
