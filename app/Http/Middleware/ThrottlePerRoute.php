<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * 30 Dec (Tsa: "Too Many Attempts" when picking the hole to watch): "throttle:60,1" counts a
 * person's requests to every such route together, so the page's own polling (fleet, watch board,
 * cameras) used up the limit of a click. Here each route counts by itself.
 */
final class ThrottlePerRoute extends ThrottleRequests
{
    /**
     * @param  Request  $request
     */
    protected function resolveRequestSignature($request): string
    {
        $route = $request->route();

        return sha1(parent::resolveRequestSignature($request).'|'.implode('|', $route->methods()).'|'.$route->uri());
    }
}
