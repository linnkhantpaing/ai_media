<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession as BaseStartSession;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Laravel remembers every plain GET as the "previous URL" that back() and failed
 * validation return to. Pages load images (the branding logo, posters, avatars)
 * through Laravel routes, so a failed sign-in could "go back" to a PNG and show
 * its bytes. Only HTML page responses are remembered here.
 */
class StartSession extends BaseStartSession
{
    private const SKIP = 'session.skip_previous_url';

    protected function handleStatefulRequest(Request $request, $session, Closure $next)
    {
        return parent::handleStatefulRequest($request, $session, function (Request $request) use ($next) {
            $response = $next($request);
            if ($response instanceof Response && ! $this->isPage($response)) {
                $request->attributes->set(self::SKIP, true);
            }

            return $response;
        });
    }

    protected function storeCurrentUrl(Request $request, $session)
    {
        if (! $request->attributes->get(self::SKIP)) {
            parent::storeCurrentUrl($request, $session);
        }
    }

    private function isPage(Response $response): bool
    {
        if ($response->isRedirection() || $response instanceof BinaryFileResponse || $response instanceof StreamedResponse) {
            return false;
        }
        $type = strtolower((string) $response->headers->get('Content-Type', 'text/html'));

        return str_starts_with($type, 'text/html');
    }
}
