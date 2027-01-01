<?php

namespace Slimani\AiAssistant\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What was chosen in the settings of the chat, encrypted: it holds keys.
 *
 * @property string $scope
 * @property array<string, mixed> $data
 */
class AssistantSettings extends Model
{
    protected $table = 'filament_ai_assistant_settings';

    protected $fillable = ['scope', 'data'];

    protected $hidden = ['data'];

    protected function casts(): array
    {
        return ['data' => 'encrypted:array'];
    }
}
