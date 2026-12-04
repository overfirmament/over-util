<?php

namespace Overfirmament\OverUtils\ToolBox;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Illuminate\Support\Str;
use Overfirmament\OverUtils\Support\TraceContext;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * @phpstan-consistent-constructor
 */
class AlarmUtil
{
    protected string $url = '';

    protected string $key = '';

    /**
     * @var int 报警次数阈值
     */
    protected int $alarmLimit = 0;

    /**
     * @var string 报警次数阈值key
     */
    protected string $alarmLimitKey = '';

    /**
     * @var int 报警次数阈值过期时间
     */
    protected int $alarmLimitExpire = 0;

    /**
     * @var string 连接名称
     */
    protected string $connection = 'default';

    protected string $traceId = '';

    protected string $prefix = '';

    /**
     * @var Client|null 复用连接池与 TLS 会话的共享客户端
     */
    protected static ?Client $client = null;

    public static function init(?string $robotName = null): static
    {
        $instance = new static;
        $robotName ??= 'default';
        $config = config("alarm.qy_wx.{$robotName}") ?: config('alarm.qy_wx.default');

        if (empty($config) || ! is_array($config)) {
            throw new \RuntimeException('请先在配置文件 [alarm.php] 中添加机器人配置');
        }

        $instance->url = (string) ($config['url'] ?? '');
        $instance->key = (string) ($config['key'] ?? '');
        $instance->connection = (string) ($config['connection'] ?? 'default');
        $instance->prefix = Str::slug((string) config('app.name'));
        $instance->traceId = TraceContext::resolve();

        return $instance;
    }

    /**
     * 复用共享 Client：连接池与 TLS 会话可跨请求复用，省去重复握手。
     * 本类无 per-request 状态，多个实例共享同一 Client 是安全的。
     */
    protected function client(): Client
    {
        return static::$client ??= new Client([
            'handler' => static::handlerStack(),
            'timeout' => 5,
            'connect_timeout' => 2,
            'http_errors' => true,
        ]);
    }

    /**
     * @param  callable|null  $handler  测试用：替换底层 handler
     */
    protected static function handlerStack(?callable $handler = null): callable
    {
        $stack = HandlerStack::create($handler);
        $stack->push(Middleware::retry(
            static fn (int $retries, RequestInterface $request, ?ResponseInterface $response, ?\Throwable $exception): bool => static::shouldRetry($retries, $response, $exception),
            static fn (int $retries): int => static::retryDelay($retries),
        ), 'retry');

        return $stack;
    }

    /**
     * 重试退避：100ms、200ms
     */
    protected static function retryDelay(int $retries): int
    {
        return (int) (100 * 2 ** ($retries - 1));
    }

    /**
     * 最多重试 2 次（共 3 次尝试）。
     */
    protected static function shouldRetry(int $retries, ?ResponseInterface $response, ?\Throwable $exception): bool
    {
        if ($retries >= 2) {
            return false;
        }

        // 连接失败、DNS、连接超时、传输超时都走 PSR-18 的网络异常接口：
        // Guzzle 7 的 ConnectException 与 Guzzle 8 的 NetworkException、
        // NetworkTimeoutException、ConnectTimeoutException 均实现该接口。
        if ($exception instanceof NetworkExceptionInterface) {
            return true;
        }

        // 只重试 5xx；4xx 与业务 errcode 保持原语义，不重试。
        return $response !== null && $response->getStatusCode() >= 500;
    }

    /**
     * 重置共享 Client（测试隔离 / 长驻进程内刷新连接池）
     */
    public static function clearClient(): void
    {
        static::$client = null;
    }

    /**
     * 有时候异常会频繁触发，为了避免报警过于频繁，可以设置报警次数阈值
     *
     *
     * @return $this
     */
    public function setLimit(int $limit, string $alarmKey, int $ttl): static
    {
        $this->alarmLimit = max(0, $limit);
        $this->alarmLimitKey = $this->prefix.':alarm:'.$alarmKey;
        $this->alarmLimitExpire = max(1, $ttl);

        return $this;
    }

    /**
     * @return $this
     */
    public function setTraceId(string $traceId): static
    {
        $this->traceId = $traceId;

        return $this;
    }

    /**
     * @return $this
     */
    public function connect(string $connect = 'default'): static
    {
        $this->connection = $connect;

        return $this;
    }

    /**
     * 判断是否达到报警次数阈值
     * true-可以通知/false-无需通知
     */
    protected function checkLimit(): bool
    {
        if (filled($this->alarmLimitKey) && filled($this->alarmLimit)) {
            $hasAlarm = (int) RedisUtil::init($this->connection)->get($this->alarmLimitKey);
            if ($hasAlarm >= $this->alarmLimit) {
                return false;
            }
        }

        return true;
    }

    protected function recordLimit(): void
    {
        if (filled($this->alarmLimitKey) && filled($this->alarmLimit)) {
            $redis = RedisUtil::init($this->connection);
            if ($redis->exists($this->alarmLimitKey)) {
                $redis->incr($this->alarmLimitKey);
            } else {
                $redis->setEx($this->alarmLimitKey, $this->alarmLimitExpire, 1);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $body
     *
     * @throws GuzzleException
     */
    protected function send(array $body): ResponseInterface
    {
        if ($this->url === '' || $this->key === '') {
            throw new \RuntimeException('请先初始化机器人配置');
        }

        $separator = str_contains($this->url, '?') ? '&' : '?';
        $url = $this->url.$separator.http_build_query(['key' => $this->key]);

        $response = $this->client()->post($url, [
            'json' => $body,
            'headers' => ['Accept' => 'application/json'],
        ]);

        $stream = $response->getBody();
        $contents = (string) $stream;

        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $payload = json_decode($contents, true);

        if (is_array($payload) && isset($payload['errcode']) && (int) $payload['errcode'] !== 0) {
            throw new \RuntimeException(
                '企业微信报警发送失败：'.($payload['errmsg'] ?? 'unknown error')
            );
        }

        $this->recordLimit();

        return $response;
    }

    /**
     * @param  string  $title
     * @param  array<array-key, mixed>|string  $content
     * @param  array<int, string>  $atMobiles
     *
     * @throws GuzzleException
     */
    public function text($title, $content, array $atMobiles = [], bool $isAtAll = false): ResponseInterface|bool
    {
        if (! $this->checkLimit()) {
            return false;
        }

        $title = (string) $title;
        $content = is_array($content)
            ? HelperUtil::autoJsonEncode($content)
            : (string) $content;

        $title .= "\n project: ".config('app.name');

        if ($this->traceId !== '') {
            $title .= "\n traceId: ".$this->traceId;
        }

        $body = [
            'msgtype' => 'text',
            'text' => [
                'content' => $title."\n".$content,
            ],
        ];

        if ($isAtAll) {
            $atMobiles = array_merge($atMobiles, ['@all']);
        }

        if ($atMobiles) {
            $body['text']['mentioned_mobile_list'] = $atMobiles;
        }

        return $this->send($body);
    }

    /**
     * @param  string  $title
     * @param  array<string, mixed>  $content
     *
     * @throws GuzzleException
     */
    public function markdown($title, array $content): ResponseInterface|bool
    {
        if (! $this->checkLimit()) {
            return false;
        }

        $body = [
            'msgtype' => 'markdown',
            'markdown' => [

            ],
        ];

        $word = (string) $title."\n";
        $word .= '#### project: '.config('app.name')."\n";

        if ($this->traceId !== '') {
            $word .= '#### traceId: '.$this->traceId."\n";
        }

        foreach ($content as $name => $line) {
            $value = is_array($line) ? HelperUtil::autoJsonEncode($line) : (string) $line;
            $word .= '>'.$name.':'.$value."\n";
        }

        $body['markdown']['content'] = $word;

        return $this->send($body);
    }
}
