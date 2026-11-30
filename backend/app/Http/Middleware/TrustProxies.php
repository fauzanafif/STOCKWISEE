<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;

/**
 * Which proxies may tell us the visitor's IP (X-Forwarded-For) and scheme: config('stockwise.trusted_proxies'),
 * from STOCKWISE_TRUSTED_PROXIES. Here: only loopback (Cloudflare Tunnel's cloudflared). On Google Cloud behind its
 * load balancer: the balancer's ranges, else every visitor reads as the balancer — one IP for the per-IP login
 * limits and "outside the office" for everyone. Read per request (bootstrap/app.php runs before .env is loaded).
 */
class TrustProxies extends Middleware
{
    protected function proxies()
    {
        $list = config('stockwise.trusted_proxies', ['127.0.0.1', '::1']);

        return $list === ['*'] ? '*' : $list;
    }
}
