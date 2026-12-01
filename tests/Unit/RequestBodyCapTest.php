<?php

declare(strict_types=1);

namespace Kandoo\Cloud\Tests\Unit;

use Kandoo\Cloud\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * P-34 review (2026-12-01) — PB-S1: the application never buffers an unbounded client body.
 *
 * Reading `php://input` whole makes the request-body limit depend on the SAPI's own buffering and on
 * `memory_limit`; the contract limit has to be enforced by the read itself. These cases pin the reader,
 * not the route: one byte over the limit is reported as overflow so the caller can answer 413, and the
 * returned string is never longer than the limit.
 */
final class RequestBodyCapTest extends TestCase
{
    private string $path = '';

    protected function setUp(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'TEST-kandoo-body-');
    }

    protected function tearDown(): void
    {
        if ($this->path !== '' && is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function testTheContractLimitIsOneMebibyte(): void
    {
        $this->assertSame(1048576, Request::MAX_BODY_BYTES);
    }

    public function testABodyUnderTheLimitIsReturnedWhole(): void
    {
        file_put_contents($this->path, str_repeat('a', 50));
        [$body, $overflowed] = Request::readLimitedBody($this->path, 100);
        $this->assertSame(str_repeat('a', 50), $body);
        $this->assertFalse($overflowed);
    }

    public function testABodyExactlyAtTheLimitIsNotOverflow(): void
    {
        file_put_contents($this->path, str_repeat('b', 100));
        [$body, $overflowed] = Request::readLimitedBody($this->path, 100);
        $this->assertSame(100, strlen($body));
        $this->assertFalse($overflowed);
    }

    public function testABodyOneByteOverTheLimitIsOverflowAndTruncatedToTheLimit(): void
    {
        file_put_contents($this->path, str_repeat('c', 101));
        [$body, $overflowed] = Request::readLimitedBody($this->path, 100);
        $this->assertTrue($overflowed);
        $this->assertSame(100, strlen($body), 'the returned body must never exceed the limit');
    }

    public function testAnUnreadableStreamIsNotAnError(): void
    {
        [$body, $overflowed] = Request::readLimitedBody(sys_get_temp_dir().'/TEST-kandoo-missing-body', 100);
        $this->assertSame('', $body);
        $this->assertFalse($overflowed);
    }

    public function testOverflowIsVisibleOnTheRequest(): void
    {
        $plain = new Request('POST', '/v1/stores/x/operation-batches', [], [], 'body');
        $this->assertFalse($plain->bodyOverflowed());
        $capped = new Request('POST', '/v1/stores/x/operation-batches', [], [], 'body', null, '', true);
        $this->assertTrue($capped->bodyOverflowed());
        $this->assertSame(4, $capped->bodyLength());
    }
}
