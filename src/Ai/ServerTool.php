<?php

namespace Slimani\AiAssistant\Ai;

use Illuminate\Support\Str;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Tools\McpTool;
use Laravel\Ai\Tools\Request;
use Laravel\Mcp\Client\Primitives\Tool;
use Throwable;

/** A tool of an MCP server added in the settings of the chat. */
class ServerTool extends McpTool
{
    public function __construct(Tool $tool, private readonly string $server, private readonly bool $ask)
    {
        parent::__construct($tool);
    }

    /** With the name of its server: two servers may both have a "search". */
    public function name(): string
    {
        $name = Str::slug($this->server, '_').'_'.preg_replace('/[^A-Za-z0-9_]+/', '_', $this->tool->name);
        $name = preg_match('/^[A-Za-z_]/', $name) ? $name : "mcp_{$name}";

        // 64 characters is what the providers accept.
        return strlen($name) <= 64 ? $name : substr($name, 0, 55).'_'.substr(md5($name), 0, 8);
    }

    public function description(): string
    {
        return "[{$this->server}] ".parent::description();
    }

    public function handle(Request $request): string
    {
        try {
            return Str::limit(parent::handle($request), 30000);
        } catch (Throwable $exception) {
            report($exception);

            return "{$this->server} did not answer.";
        }
    }

    /** Reading is free when the server says the tool only reads. */
    protected function needsApproval(Request $request): Approval|bool
    {
        return $this->ask && ($this->tool->annotations['readOnlyHint'] ?? false) !== true;
    }
}
