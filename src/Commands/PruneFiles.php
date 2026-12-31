<?php

namespace Slimani\AiAssistant\Commands;

use Illuminate\Console\Command;
use Slimani\AiAssistant\Support\Attachments;

class PruneFiles extends Command
{
    protected $signature = 'filament-ai-assistant:prune {--days=30 : Keep the files of this many days}';

    protected $description = 'Delete old files that were sent in the assistant chat';

    public function handle(): int
    {
        $this->components->info('Days of files deleted: '.Attachments::prune(max(1, (int) $this->option('days'))));

        return self::SUCCESS;
    }
}
