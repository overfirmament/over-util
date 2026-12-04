<?php

namespace Overfirmament\OverUtils\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Overfirmament\OverUtils\ToolBox\AlarmUtil;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;

class AlarmUtilTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        AlarmUtil::clearClient();
        TestingAlarmUtil::$mock = null;

        config([
            'alarm.qy_wx.default.url' => 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send',
            'alarm.qy_wx.default.key' => 'test-key',
        ]);
    }

    protected function tearDown(): void
    {
        AlarmUtil::clearClient();
        TestingAlarmUtil::$mock = null;

        parent::tearDown();
    }

    #[Test]
    public function it_reuses_the_same_client_between_calls(): void
    {
        $alarm = TestingAlarmUtil::init();

        $this->assertSame($alarm->httpClient(), $alarm->httpClient());
    }

    #[Test]
    public function it_reuses_the_same_client_between_instances(): void
    {
        $this->assertSame(
            TestingAlarmUtil::init()->httpClient(),
            TestingAlarmUtil::init('default')->httpClient()
        );
    }

    #[Test]
    public function it_rebuilds_the_client_after_clearing(): void
    {
        $alarm = TestingAlarmUtil::init();
        $before = $alarm->httpClient();

        AlarmUtil::clearClient();

        $this->assertNotSame($before, $alarm->httpClient());
    }

    #[Test]
    public function it_retries_server_errors_then_succeeds(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'boom'),
            new Response(503, [], 'unavailable'),
            new Response(200, [], '{"errcode":0,"errmsg":"ok"}'),
        ]);
        TestingAlarmUtil::$mock = $mock;

        $response = TestingAlarmUtil::init()->text('标题', '内容');

        $this->assertNotFalse($response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $mock->count(), '三次响应应全部被消费');
    }

    #[Test]
    public function it_retries_network_exceptions_then_succeeds(): void
    {
        $request = new Request('POST', 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send');
        $mock = new MockHandler([
            new ConnectException('connection refused', $request),
            new NetworkTimeoutException('read timed out', $request),
            new Response(200, [], '{"errcode":0}'),
        ]);
        TestingAlarmUtil::$mock = $mock;

        $response = TestingAlarmUtil::init()->text('标题', '内容');

        $this->assertNotFalse($response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $mock->count());
    }

    /**
     * Guzzle 7 没有 NetworkException 类，只有实现 PSR-18 接口的 ConnectException。
     * 用非 Guzzle 的 PSR-18 网络异常锁定这条兼容路径。
     */
    #[Test]
    public function it_retries_any_psr_network_exception(): void
    {
        $mock = new MockHandler([
            new FakePsrNetworkException('network unreachable', new Request('POST', 'https://example.test')),
            new Response(200, [], '{"errcode":0}'),
        ]);
        TestingAlarmUtil::$mock = $mock;

        $response = TestingAlarmUtil::init()->text('标题', '内容');

        $this->assertNotFalse($response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $mock->count());
    }

    #[Test]
    public function it_does_not_retry_client_errors(): void
    {
        $mock = new MockHandler([new Response(400, [], 'bad request')]);
        TestingAlarmUtil::$mock = $mock;

        try {
            TestingAlarmUtil::init()->text('标题', '内容');
            $this->fail('预期抛出 ClientException');
        } catch (ClientException) {
            $this->assertSame(0, $mock->count(), '4xx 不应重试');
        }
    }

    #[Test]
    public function it_gives_up_after_two_retries(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'boom'),
            new Response(500, [], 'boom'),
            new Response(500, [], 'boom'),
            new Response(500, [], 'boom'),
        ]);
        TestingAlarmUtil::$mock = $mock;

        try {
            TestingAlarmUtil::init()->text('标题', '内容');
            $this->fail('预期抛出 ServerException');
        } catch (ServerException) {
            $this->assertSame(1, $mock->count(), '最多尝试 3 次，第 4 个响应不应被消费');
        }
    }

    #[Test]
    public function it_does_not_retry_business_error_code(): void
    {
        $mock = new MockHandler([
            new Response(200, [], '{"errcode":93000,"errmsg":"invalid webhook url"}'),
        ]);
        TestingAlarmUtil::$mock = $mock;

        try {
            TestingAlarmUtil::init()->text('标题', '内容');
            $this->fail('预期抛出 RuntimeException');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('invalid webhook url', $exception->getMessage());
            $this->assertSame(0, $mock->count(), '业务错误码不应重试');
        }
    }
}

/**
 * 非 Guzzle 的 PSR-18 网络异常：验证 shouldRetry() 依赖接口而非具体类。
 */
class FakePsrNetworkException extends \RuntimeException implements NetworkExceptionInterface
{
    public function __construct(string $message, private readonly RequestInterface $request)
    {
        parent::__construct($message);
    }

    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}

/**
 * 用 MockHandler 替换底层 handler，并把重试退避压到 0 以保证测试速度。
 */
class TestingAlarmUtil extends AlarmUtil
{
    public static ?MockHandler $mock = null;

    protected static function handlerStack(?callable $handler = null): callable
    {
        return parent::handlerStack(static::$mock);
    }

    protected static function retryDelay(int $retries): int
    {
        return 0;
    }

    public function httpClient(): Client
    {
        return $this->client();
    }
}
