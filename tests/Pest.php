<?php

use Livewire\Features\SupportTesting\Testable;
use Slimani\AiAssistant\Support\PageSession;
use Slimani\AiAssistant\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

/** @param  list<string>  $selected */
function openOn(Testable $page, array $selected = [], string $url = 'https://site.test/admin/here'): PageSession
{
    return PageSession::start('1', json_encode($page->snapshot), $selected, $url);
}
