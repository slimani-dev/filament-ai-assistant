<?php

namespace Slimani\Assistant\Engines;

use Closure;
use Slimani\Assistant\Reply;
use Slimani\Assistant\Support\OpenPage;
use Slimani\Assistant\Support\PageSession;

/** The AI behind the chat. */
interface Engine
{
    /** @param  Closure(string): PageSession  $keepPage  keeps the open page under an id, for PageTools to use while the answer is written */
    public function reply(string $message, Closure $keepPage): Reply;

    /** @return list<array{icon: string, title: string, hint: string}> the title is sent as the message */
    public function suggestions(?OpenPage $page): array;
}
