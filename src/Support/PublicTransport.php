<?php

namespace Slimani\AiAssistant\Support;

use Illuminate\Http\Client\PendingRequest;
use Laravel\Mcp\Client\Exceptions\TransportException;
use Laravel\Mcp\Client\Transport\HttpTransport;

/** To an MCP server a user added: this runs inside the network of the server, so only public addresses. */
class PublicTransport extends HttpTransport
{
    protected function request(array $headers = []): PendingRequest
    {
        $target = str_starts_with($this->url, 'https://') ? PageReader::publicAddress($this->url) : null;

        if ($target === null) {
            throw new TransportException('This address is not on the public internet.');
        }

        return parent::request($headers)->withOptions(['proxy' => '', 'curl' => [CURLOPT_RESOLVE => [$target]]]);
    }
}
