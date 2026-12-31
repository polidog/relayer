<?php

declare(strict_types=1);

namespace Polidog\Relayer\Tests\Http\Client;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Polidog\Relayer\Http\Client\CurlHttpClient;
use Polidog\Relayer\Http\Client\HttpClientException;

final class CurlHttpClientTest extends TestCase
{
    #[DataProvider('provideOnlyHttpSchemesAreRequestedCases')]
    public function testOnlyHttpSchemesAreRequested(string $url): void
    {
        $this->expectException(HttpClientException::class);
        $this->expectExceptionMessage('(cURL ' . \CURLE_UNSUPPORTED_PROTOCOL . ')');

        (new CurlHttpClient(connectTimeout: 2))->get($url);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideOnlyHttpSchemesAreRequestedCases(): iterable
    {
        // This file exists, so only the scheme can make the request fail.
        yield 'file' => ['file://' . __FILE__];

        yield 'uppercase file' => ['FILE://' . __FILE__];

        // Nothing listens on port 1: a permitted scheme fails to connect.
        yield 'ftp' => ['ftp://127.0.0.1:1/'];

        yield 'gopher' => ['gopher://127.0.0.1:1/_x'];
    }

    #[DataProvider('provideHttpSchemesReachTheNetworkCases')]
    public function testHttpSchemesReachTheNetwork(string $url): void
    {
        $this->expectException(HttpClientException::class);
        $this->expectExceptionMessage('(cURL ' . \CURLE_COULDNT_CONNECT . ')');

        (new CurlHttpClient(connectTimeout: 2))->get($url);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideHttpSchemesReachTheNetworkCases(): iterable
    {
        yield 'http' => ['http://127.0.0.1:1/'];

        yield 'https' => ['https://127.0.0.1:1/'];
    }
}
