<?php

declare(strict_types=1);

namespace App\Tests\Unit\Http;

use App\Http\RefererReturnPath;
use App\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RefererReturnPathTest extends TestCase
{
    /** @param array<string, string> $server */
    private function resolve(array $server): string
    {
        return (new RefererReturnPath())->resolve(new Request('GET', '/lang/en', server: $server));
    }

    public function testSameHostRefererGivesItsPathAndQuery(): void
    {
        $path = $this->resolve([
            'HTTP_HOST' => 'localhost:8080',
            'HTTP_REFERER' => 'http://localhost:8080/standings?filter=risk&q=ver#top',
        ]);

        self::assertSame('/standings?filter=risk&q=ver', $path);
    }

    public function testHostIsComparedWithoutPortAndCase(): void
    {
        $path = $this->resolve(['HTTP_HOST' => 'Example.org', 'HTTP_REFERER' => 'http://example.org:10330/incidents/7']);

        self::assertSame('/incidents/7', $path);
    }

    public function testForwardedHostIsAcceptedBehindAProxy(): void
    {
        $path = $this->resolve([
            'HTTP_HOST' => '127.0.0.1:10330',
            'HTTP_X_FORWARDED_HOST' => 'apex.example.org, proxy.internal',
            'HTTP_REFERER' => 'https://apex.example.org/standings',
        ]);

        self::assertSame('/standings', $path);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function unsafeReferers(): array
    {
        return [
            'no referer' => [['HTTP_HOST' => 'localhost:8080']],
            'empty referer' => [['HTTP_HOST' => 'localhost:8080', 'HTTP_REFERER' => '']],
            'foreign host' => [['HTTP_HOST' => 'localhost:8080', 'HTTP_REFERER' => 'https://evil.example/incidents']],
            'host as subdomain of attacker' => [['HTTP_HOST' => 'localhost', 'HTTP_REFERER' => 'http://localhost.evil.example/x']],
            'protocol-relative path' => [['HTTP_HOST' => 'localhost', 'HTTP_REFERER' => 'http://localhost//evil.example/x']],
            'protocol-relative referer' => [['HTTP_HOST' => 'localhost', 'HTTP_REFERER' => '//evil.example/x']],
            'backslash path' => [['HTTP_HOST' => 'localhost', 'HTTP_REFERER' => 'http://localhost/\\evil.example']],
            'relative referer' => [['HTTP_HOST' => 'localhost', 'HTTP_REFERER' => '/incidents']],
            'javascript scheme' => [['HTTP_HOST' => 'localhost', 'HTTP_REFERER' => 'javascript://localhost/%0aalert(1)']],
            'no host header' => [['HTTP_REFERER' => 'http://localhost/incidents']],
            'header injection' => [['HTTP_HOST' => 'localhost', 'HTTP_REFERER' => "http://localhost/x\r\nSet-Cookie: a=b"]],
        ];
    }

    /** @param array<string, string> $server */
    #[DataProvider('unsafeReferers')]
    public function testUnsafeOrMissingRefererFallsBackToRoot(array $server): void
    {
        self::assertSame('/', $this->resolve($server));
    }

    public function testSameHostWithoutPathGivesRoot(): void
    {
        self::assertSame('/', $this->resolve(['HTTP_HOST' => 'localhost', 'HTTP_REFERER' => 'http://localhost']));
    }
}
