<?php

return [

    /*
     * Answers are written in a queued job. Leave empty for the default connection and queue.
     * With the "sync" driver everything works except looking at the page again during an answer.
     */
    'queue' => [
        'connection' => env('ASSISTANT_QUEUE_CONNECTION'),
        'queue' => env('ASSISTANT_QUEUE'),
    ],

    /*
     * Seconds a whole answer may take. Keep it under the "retry_after" of the queue connection
     * (90 by default in Laravel), or a slow answer is started twice.
     */
    'timeout' => (int) env('ASSISTANT_TIMEOUT', 85),

    /* Pictures, PDFs and text files sent in the chat. Use a private disk. */
    'files' => [
        'disk' => env('ASSISTANT_DISK', 'local'),
        'directory' => 'filament-ai-assistant',
    ],

];
