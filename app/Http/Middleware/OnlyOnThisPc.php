<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\LocalMapper;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 1 Jan 2027: the mapper on a pilot's PC answers that PC only, under its own address (a website
 * can't reach it by pointing a name at 127.0.0.1). On the corp's server this does nothing.
 */
final class OnlyOnThisPc
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (config('local.enabled')) {
            abort_unless(LocalMapper::on() && in_array($request->ip(), ['127.0.0.1', '::1'], true) && $request->getHost() === '127.0.0.1', 403);
        }

        return $next($request);
    }
}
