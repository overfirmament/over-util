<?php

namespace Overfirmament\OverUtils\Http\Saloon\Middleware;

use Overfirmament\OverUtils\Http\Saloon\SaloonTrace;
use Saloon\Contracts\RequestMiddleware;
use Saloon\Http\PendingRequest;

final class PropagateSaloonTrace implements RequestMiddleware
{
    #[\Override]
    public function __invoke(PendingRequest $pendingRequest): void
    {
        if (! SaloonTrace::shouldPropagate()) {
            return;
        }

        SaloonTrace::prepare($pendingRequest);
    }
}
