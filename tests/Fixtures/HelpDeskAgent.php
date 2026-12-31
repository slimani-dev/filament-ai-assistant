<?php

namespace Slimani\AiAssistant\Tests\Fixtures;

use Slimani\AiAssistant\Ai\PanelAgent;
use Slimani\AiAssistant\Tests\Fixtures\Tools\TakeFile;

class HelpDeskAgent extends PanelAgent
{
    public const array PAGE_TOOLS = [...parent::PAGE_TOOLS, TakeFile::class];
}
