<?php

namespace Slimani\AiAssistant\Support;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Date;
use Throwable;

/** What a provider said when it did not answer. */
class Refusal
{
    /**
     * @template T of Throwable
     *
     * @param  class-string<T>  ...$classes
     * @return T|null
     */
    public static function find(?Throwable $exception, string ...$classes): ?Throwable
    {
        for (; $exception !== null; $exception = $exception->getPrevious()) {
            foreach ($classes as $class) {
                if ($exception instanceof $class) {
                    return $exception;
                }
            }
        }

        return null;
    }

    /** Seconds until it takes messages again, when it says so: a number or a date. */
    public static function retryAfter(?Throwable $exception): ?int
    {
        $header = trim((string) self::find($exception, RequestException::class)?->response?->header('Retry-After'));

        if ($header === '') {
            return null;
        }

        $seconds = is_numeric($header) ? (int) ceil((float) $header) : rescue(fn (): int => (int) ceil(Date::now()->diffInSeconds(Date::parse($header))), 0, false);

        return $seconds > 0 ? $seconds : null;
    }
}
