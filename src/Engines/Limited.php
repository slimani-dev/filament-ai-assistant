<?php

namespace Slimani\AiAssistant\Engines;

/** An engine that can say how many messages are left, for AssistantPlugin::showLimits(). */
interface Limited
{
    /**
     * The limit closest to its end. resets is a timestamp, null when nothing was used. label replaces “:left of :limit messages left”.
     *
     * @return array{left: int, limit: int, resets: ?int, label?: string}|null
     */
    public function limits(): ?array;
}
