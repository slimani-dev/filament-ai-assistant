<?php

namespace Slimani\Assistant\Engines;

use Slimani\Assistant\Reply;

/** An engine that answers later, from a queue: it returns Reply::pending() and the chat asks until it is ready. */
interface Deferred
{
    /** The answer, or null while it is still being written. */
    public function check(string $token): ?Reply;

    /** The user's yes or no to what a reply asked with Reply::approval(). */
    public function decide(string $token, bool $approved): void;

    /** A new conversation begins: forget what was said. */
    public function forget(): void;
}
