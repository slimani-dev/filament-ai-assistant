<?php

namespace Slimani\AiAssistant\Engines;

use Closure;
use Illuminate\Http\UploadedFile;
use Slimani\AiAssistant\Reply;
use Slimani\AiAssistant\Support\OpenPage;
use Slimani\AiAssistant\Support\PageSession;

/** The AI behind the chat. */
interface Engine
{
    /**
     * @param  Closure(string): PageSession  $keepPage  keeps the open page under an id, for PageTools to use while the answer is written
     * @param  list<UploadedFile>  $files  pictures, PDFs and text files sent with the message
     * @param  string  $conversation  the chat it was written in
     */
    public function reply(string $message, Closure $keepPage, array $files = [], string $conversation = ''): Reply;

    /** @return list<array{icon: string, title: string, hint: string}> the title is sent as the message */
    public function suggestions(?OpenPage $page): array;
}
