<?php

namespace Overfirmament\OverUtils\Http\Saloon\Middleware;

use Overfirmament\OverUtils\Http\Saloon\SaloonLogger;
use Saloon\Contracts\RequestMiddleware;
use Saloon\Http\PendingRequest;

final class LogSaloonRequest implements RequestMiddleware
{
    #[\Override]
    public function __invoke(PendingRequest $pendingRequest): void
    {
        if (! SaloonLogger::enabled()) {
            return;
        }

        // The start time must be recorded even when request logging is disabled
        // so the response and fatal logs can still report the duration.
        SaloonLogger::markStarted($pendingRequest);

        if (! SaloonLogger::logRequestEnabled() || ! SaloonLogger::shouldLog($pendingRequest)) {
            return;
        }

        SaloonLogger::recordRequest($pendingRequest);
    }
}
