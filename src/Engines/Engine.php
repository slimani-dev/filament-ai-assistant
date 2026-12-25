<?php

namespace Slimani\Assistant\Engines;

use Slimani\Assistant\Reply;
use Slimani\Assistant\Support\OpenPage;
use Slimani\Assistant\Support\Resources;

/** Understands a message and answers with interface blocks and browser actions. */
interface Engine
{
    public function reply(string $message, ?OpenPage $page, Resources $resources): Reply;

    /** @return list<array{icon: string, title: string, hint: string, send: string}> */
    public function suggestions(?OpenPage $page): array;
}
