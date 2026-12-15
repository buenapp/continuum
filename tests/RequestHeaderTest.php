<?php

namespace Continuum\Tests;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Continuum\Http\RequestHeader;

class RequestHeaderTest extends TestCase {

    /** @var array<string,mixed> */
    private array $serverBackup = [];

    protected function setUp(): void {
        $this->serverBackup = $_SERVER;
    }

    protected function tearDown(): void {
        $_SERVER = $this->serverBackup;
    }

    public function testServerFallbackReadsApiKeyAndAuthorization(): void {
        $_SERVER['HTTP_X_API_KEY'] = 'key-from-server';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer token-from-server';

        $this->assertSame('key-from-server', RequestHeader::get('X-Api-Key'));
        $this->assertSame('Bearer token-from-server', RequestHeader::get('Authorization'));
    }

    public function testServerFallbackIsCaseInsensitiveOnTheRequestedName(): void {
        $_SERVER['HTTP_X_API_KEY'] = 'key-from-server';

        $this->assertSame('key-from-server', RequestHeader::get('x-api-key'));
        $this->assertSame('key-from-server', RequestHeader::get('X-API-KEY'));
    }

    public function testMissingHeaderIsNull(): void {
        unset($_SERVER['HTTP_X_API_KEY'], $_SERVER['HTTP_AUTHORIZATION']);

        $this->assertNull(RequestHeader::get('X-Api-Key'));
        $this->assertNull(RequestHeader::get('Authorization'));
    }

    public function testNonStringServerValueIsNull(): void {
        $_SERVER['HTTP_X_API_KEY'] = ['not', 'a', 'string'];

        $this->assertNull(RequestHeader::get('X-Api-Key'));
    }

    public function testNoSapiHeaderApiYieldsAnEmptyMap(): void {
        // CLI has neither getallheaders() nor apache_request_headers().
        $this->assertSame([], RequestHeader::all());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSapiHeadersWinOverServerAndMatchCaseInsensitively(): void {
        if (function_exists('getallheaders')) {
            $this->markTestSkipped('A real getallheaders() is available in this SAPI.');
        }
        $GLOBALS['continuum_test_sapi_headers'] = [
            'authorization' => 'Bearer token-from-sapi',
            'X-Api-Key' => 'key-from-sapi',
        ];
        require __DIR__ . '/fixtures/sapi-headers.php';

        $_SERVER['HTTP_X_API_KEY'] = 'key-from-server';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer token-from-server';

        $this->assertSame('key-from-sapi', RequestHeader::get('X-Api-Key'));
        $this->assertSame('Bearer token-from-sapi', RequestHeader::get('Authorization'));
        $this->assertNull(RequestHeader::get('X-Absent-Header'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testNonStringSapiValueDoesNotFallBackToServer(): void {
        if (function_exists('getallheaders')) {
            $this->markTestSkipped('A real getallheaders() is available in this SAPI.');
        }
        $GLOBALS['continuum_test_sapi_headers'] = ['X-Api-Key' => ['not', 'a', 'string']];
        require __DIR__ . '/fixtures/sapi-headers.php';

        $_SERVER['HTTP_X_API_KEY'] = 'key-from-server';

        $this->assertNull(RequestHeader::get('X-Api-Key'));
    }
}
