<?php

namespace Slimani\AiAssistant\Support;

use Closure;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use GuzzleHttp\Psr7\DroppingStream;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/** Opens a public web page and keeps what a text alone loses: its links, profiles, pictures and the data it gives to search engines. */
class PageReader
{
    private const int MAX_BYTES = 4_000_000;

    private const string PROFILES = '~(^|\.)(facebook\.com|fb\.com|instagram\.com|linkedin\.com|x\.com|twitter\.com|threads\.net|youtube\.com|tiktok\.com|github\.com|gitlab\.com|t\.me|telegram\.me|wa\.me|whatsapp\.com|pinterest\.com|snapchat\.com|behance\.net|dribbble\.com|medium\.com|mastodon\.social|bsky\.app)$~';

    /** @var (Closure(string): list<string>)|null for tests: the addresses of a host */
    public static ?Closure $resolveUsing = null;

    /** @param  Closure(string): bool  $allows  asked again after each redirect */
    public function __construct(private readonly Closure $allows) {}

    /** @return array{url: string, title: string, text: string, profiles: list<string>, links: list<array{text: string, url: string}>, pictures: list<array{url: string, about: string}>, data: string}|null */
    public function page(string $url): ?array
    {
        $response = $this->get($url, 'text/html,application/xhtml+xml');

        if ($response === null || ! preg_match('~html|text/plain~i', $response[1]->header('Content-Type'))) {
            return null;
        }

        return $this->parse($response[0], $response[1]->body(), $response[1]->header('Content-Type'));
    }

    /** @return array{contents: string, mime: string}|null */
    public function picture(string $url): ?array
    {
        $answer = $this->get($url, 'image/*');
        $contents = $answer === null ? '' : $answer[1]->body();
        $info = $contents === '' ? false : @getimagesizefromstring($contents);
        $mime = $info === false ? null : $info['mime'];

        return in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'], true) ? ['contents' => $contents, 'mime' => $mime] : null;
    }

    /** @return array{string, Response}|null the last address and its answer */
    private function get(string $url, string $accept): ?array
    {
        for ($hop = 0; $hop < 4; $hop++) {
            $target = ($this->allows)($url) ? self::publicAddress($url) : null;

            if ($target === null) {
                return null;
            }

            try {
                $response = Http::timeout(15)->connectTimeout(5)->withoutRedirecting()
                    ->withHeaders(['Accept' => $accept, 'Accept-Encoding' => 'identity', 'User-Agent' => 'Mozilla/5.0 (compatible; FilamentAiAssistant)'])
                    ->withOptions(['proxy' => '', 'curl' => [
                        // The address that was checked, not one looked up again.
                        CURLOPT_RESOLVE => [$target],
                    ], 'sink' => new DroppingStream(Utils::streamFor(fopen('php://temp', 'r+')), self::MAX_BYTES)])->get($url);
            } catch (Throwable) {
                return null;
            }

            if (! $response->redirect() || $response->header('Location') === '') {
                return $response->successful() && strlen($response->body()) <= self::MAX_BYTES ? [$url, $response] : null;
            }

            $url = self::absolute($url, $response->header('Location')) ?? '';
        }

        return null;
    }

    /** Host, port and address for curl. Null when it is not on the public internet: this runs inside the network of the server. */
    private static function publicAddress(string $url): ?string
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        // A plain name only, so that curl reads the same host as we do.
        if (preg_match('~^(?=.*[a-z])[a-z0-9-]+(\.[a-z0-9-]+)+$~', $host) !== 1 || ! in_array($scheme, ['http', 'https'], true) || ! in_array($port, [80, 443], true) || isset($parts['user'])) {
            return null;
        }

        $addresses = self::$resolveUsing !== null ? (self::$resolveUsing)($host) : (gethostbynamel($host) ?: array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'));

        foreach ($addresses as $address) {
            $public = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false && (! str_contains($address, ':') || preg_match('~^[23]~', $address) === 1 && ! str_starts_with($address, '2002:'));

            if (! $public) {
                return null;
            }
        }

        return $addresses === [] ? null : "{$host}:{$port}:".(str_contains($addresses[0], ':') ? "[{$addresses[0]}]" : $addresses[0]);
    }

    /** @return array{url: string, title: string, text: string, profiles: list<string>, links: list<array{text: string, url: string}>, pictures: list<array{url: string, about: string}>, data: string} */
    private function parse(string $url, string $html, string $type): array
    {
        $charset = preg_match('~charset=["\']?([\w-]+)~i', $type.' '.substr($html, 0, 2000), $match) === 1 ? $match[1] : 'UTF-8';
        $html = rescue(fn (): string => (string) mb_convert_encoding($html, 'UTF-8', $charset), $html, false);
        $document = new DOMDocument;
        $before = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.($html === '' ? '<p></p>' : $html), LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        $xpath = new DOMXPath($document);
        $one = fn (string $query): string => Str::squish((string) $xpath->evaluate("string({$query})"));
        $data = [];

        foreach ($xpath->query('//script[@type="application/ld+json"]') ?: [] as $script) {
            $json = json_decode($script->textContent, true);
            $json === null || $data[] = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $pictures = [];
        $picture = function (string $address, string $about) use (&$pictures, $url): void {
            $address = self::absolute($url, $address);
            $address === null || preg_match('~\.svg(\?|$)~i', $address) === 1 || $pictures[$address] ??= ['url' => $address, 'about' => Str::limit(Str::squish($about), 120)];
        };
        $main = $one('//meta[@property="og:image"]/@content');
        $main === '' || $picture($main, 'The main picture of the page. '.$one('//meta[@property="og:image:alt"]/@content'));

        foreach ($xpath->query('//img[@src]') ?: [] as $image) {
            $image instanceof DOMElement && $picture($image->getAttribute('src'), $image->getAttribute('alt'));
        }

        [$links, $profiles] = [[], []];

        foreach ($xpath->query('//a[@href]') ?: [] as $link) {
            if (! $link instanceof DOMElement) {
                continue;
            }

            $href = trim($link->getAttribute('href'));
            $address = preg_match('~^(mailto|tel):~i', $href) === 1 ? $href : self::absolute($url, $href);

            if ($address === null || str_starts_with($href, '#') || str_contains($href, '/cdn-cgi/')) {
                continue;
            }

            // Often only an icon.
            $text = Str::squish($link->textContent) ?: $link->getAttribute('aria-label') ?: $link->getAttribute('title') ?: (string) $xpath->evaluate('string(.//img/@alt)', $link);

            if (preg_match(self::PROFILES, strtolower((string) parse_url($address, PHP_URL_HOST))) === 1) {
                preg_match('~/(sharer|share|intent|dialog)\b~i', $address) === 1 || $profiles[$address] = $address;
            } else {
                $links[$address] ??= ['text' => Str::limit(Str::squish($text), 100), 'url' => $address];
            }
        }

        foreach ($xpath->query('//script|//style|//noscript|//template|//svg|//head') ?: [] as $node) {
            $node->parentNode?->removeChild($node);
        }

        $description = '';

        if (preg_match('~<meta[^>]+name=["\']description["\'][^>]*>~i', $html, $match) === 1 && preg_match('~content=(["\'])(.*?)\1~is', $match[0], $content) === 1) {
            $description = html_entity_decode($content[2], ENT_QUOTES | ENT_HTML5);
        }

        $title = preg_match('~<title[^>]*>(.*?)</title>~is', $html, $match) === 1 ? Str::squish(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5)) : '';
        $text = trim((string) preg_replace(['~[^\S\n]+~u', '~ ?\n[ \n]*~'], [' ', "\n"], self::text($document)));

        return [
            'url' => $url, 'title' => Str::limit($title, 200), 'text' => trim($description."\n".$text),
            'profiles' => array_slice(array_values($profiles), 0, 20), 'links' => array_slice(array_values($links), 0, 60),
            'pictures' => array_slice(array_values($pictures), 0, 20), 'data' => Str::limit(implode("\n", $data), 4000, ''),
        ];
    }

    private static function text(DOMNode $node): string
    {
        $text = '';

        foreach ($node->childNodes as $child) {
            $text .= match (true) {
                $child->nodeType === XML_TEXT_NODE => str_replace("\n", ' ', (string) $child->nodeValue),
                $child instanceof DOMElement => in_array($child->nodeName, ['a', 'abbr', 'b', 'code', 'em', 'i', 'mark', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u'], true) ? self::text($child) : "\n".self::text($child)."\n",
                default => '',
            };
        }

        return $text;
    }

    private static function absolute(string $base, string $address): ?string
    {
        try {
            $url = (string) UriResolver::resolve(new Uri($base), new Uri(trim($address)))->withFragment('');
        } catch (Throwable) {
            return null;
        }

        return preg_match('~^https?://~i', $url) === 1 ? $url : null;
    }
}
