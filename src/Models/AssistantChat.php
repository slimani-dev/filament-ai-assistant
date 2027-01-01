<?php

namespace Slimani\AiAssistant\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * An account on another service, such as Telegram, that a user connected to talk to the assistant from there.
 *
 * @property int $id
 * @property int $settings_id
 * @property string $channel
 * @property string $external_id
 * @property ?string $name
 * @property string $user_type
 * @property string $user_id
 * @property string $panel
 * @property ?string $tenant_type
 * @property ?string $tenant_id
 * @property string $locale
 * @property string $conversation
 * @property-read ?AssistantSettings $settings
 * @property-read ?Model $user
 * @property-read ?Model $tenant
 */
class AssistantChat extends Model
{
    protected $table = 'filament_ai_assistant_chats';

    protected $guarded = ['id'];

    /** @return BelongsTo<AssistantSettings, $this> */
    public function settings(): BelongsTo
    {
        return $this->belongsTo(AssistantSettings::class, 'settings_id');
    }

    /** @return MorphTo<Model, $this> */
    public function user(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return MorphTo<Model, $this> */
    public function tenant(): MorphTo
    {
        return $this->morphTo();
    }
}
