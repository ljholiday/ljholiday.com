<?php

declare(strict_types=1);

namespace LjHoliday\Framework\Contracts;

use Closure;
use LjHoliday\Framework\Http\Request;
use LjHoliday\Framework\Http\Response;

interface Middleware
{
    /** @param Closure(Request): Response $next */
    public function process(Request $request, Closure $next): Response;
}
