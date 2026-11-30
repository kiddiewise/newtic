<?php

namespace App\Http\Middleware;

use App\Support\CartShoppingReturn;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RememberCartShoppingPage
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        // Record actual successful HTML page visits, not search suggestions,
        // pagination JSON, prefetches, redirects, errors or background requests.
        if ($request->isMethod('GET') && $response->getStatusCode() === 200
            && str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')
            && !$request->expectsJson()
            && !$request->headers->has('Purpose') && !$request->headers->has('Sec-Purpose')
            && in_array($request->headers->get('Sec-Fetch-Dest'), [null, 'document'], true)) {
            CartShoppingReturn::remember($request);
        }
        return $response;
    }
}
