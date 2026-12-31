<?php

namespace Overfirmament\OverUtils\Http\Saloon;

use Overfirmament\OverUtils\Support\TraceContext;
use Saloon\Http\PendingRequest;

/**
 * Resolves and propagates the trace header for outgoing Saloon requests.
 *
 * Trace handling is independent from request/response logging: it is
 * controlled solely by the `overutil.saloon.trace` configuration.
 */
final class SaloonTrace
{
    public const string TRACE_KEY = 'overutil.saloon.trace';

    /**
     * Whether the outgoing request should receive the resolved trace header.
     */
    public static function shouldPropagate(): bool
    {
        $header = config('overutil.saloon.trace.header');

        return is_string($header)
            && $header !== ''
            && (bool) config('overutil.saloon.trace.propagate', true);
    }

    /**
     * Resolve the trace once per request, store it for logging and propagate it.
     */
    public static function prepare(PendingRequest $pendingRequest): void
    {
        $trace = self::resolve($pendingRequest);

        if ($trace === '') {
            return;
        }

        $pendingRequest->config()->add(self::TRACE_KEY, $trace);

        self::propagate($pendingRequest, $trace);
    }

    /**
     * Prefer an explicit request header, then fall back to the ambient context.
     */
    public static function resolve(PendingRequest $pendingRequest): string
    {
        $header = config('overutil.saloon.trace.header');

        if (is_string($header) && $header !== '') {
            $value = self::headerValue($pendingRequest->headers()->all(), $header);

            if ($value !== '') {
                return $value;
            }
        }

        return TraceContext::resolve();
    }

    /**
     * Inject the trace header into the outgoing request unless it is already set.
     */
    public static function propagate(PendingRequest $pendingRequest, string $trace): void
    {
        $header = config('overutil.saloon.trace.header');

        if (! is_string($header) || $header === '') {
            return;
        }

        if (! (bool) config('overutil.saloon.trace.propagate', true)) {
            return;
        }

        if (self::headerValue($pendingRequest->headers()->all(), $header) !== '') {
            return;
        }

        $pendingRequest->headers()->add($header, $trace);
    }

    /**
     * Trace value used by the logger. Reads the propagated value when present
     * and otherwise resolves it without injecting any header.
     */
    public static function traceFor(PendingRequest $pendingRequest): string
    {
        $stored = $pendingRequest->config()->get(self::TRACE_KEY);

        if (is_string($stored) && $stored !== '') {
            return $stored;
        }

        return self::resolve($pendingRequest);
    }

    /**
     * @param  array<string, mixed>  $headers
     */
    private static function headerValue(array $headers, string $name): string
    {
        foreach ($headers as $key => $value) {
            if (strcasecmp((string) $key, $name) !== 0) {
                continue;
            }

            if (is_array($value)) {
                $value = reset($value);
            }

            return is_scalar($value) ? trim((string) $value) : '';
        }

        return '';
    }
}
