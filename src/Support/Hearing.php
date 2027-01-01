<?php

namespace Slimani\AiAssistant\Support;

use Laravel\Ai\Ai;
use Laravel\Ai\Contracts\Providers\TranscriptionProvider;
use Laravel\Ai\Transcription;
use Slimani\AiAssistant\AiModel;
use Slimani\AiAssistant\AssistantPlugin;
use Throwable;

/** Writes down a voice note with the first provider in use that can listen. */
class Hearing
{
    /** @return ?string null when none can */
    public static function write(string $contents, string $mime): ?string
    {
        $names = collect(AssistantPlugin::get()->getModels() ?? [])->unique(fn (AiModel $model): string => $model->provider)->map(fn (AiModel $model): string => $model->register())
            ->push(config('ai.default_for_transcription'))->filter()->unique();

        foreach ($names as $name) {
            try {
                if (Ai::textProvider($name) instanceof TranscriptionProvider) {
                    return trim(Transcription::fromBase64(base64_encode($contents), $mime)->timeout(60)->generate($name)->text);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return null;
    }
}
