<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/** A local storefront destination, never browser history or arbitrary redirects. */
final class CartShoppingReturn
{
    private const KEY = 'cart_shopping_return';
    private const ROUTES = [
        'home', 'category.show', 'product.show', 'search', 'wishlist.index',
        'blog.index', 'blog.category', 'blog.show', 'legal.show', 'content.show',
    ];

    public static function remember(Request $request): void
    {
        if (!in_array($request->route()?->getName(), self::ROUTES, true)) {
            return;
        }

        if ($path = self::localPage($request, $request->getRequestUri())) {
            $request->session()->put(self::KEY, $path);
        }
    }

    public static function destination(Request $request): string
    {
        $origin = $request->getSchemeAndHttpHost();
        $referer = $request->headers->get('referer');
        // Prefer the actual originating tab if a same-origin shopping referrer exists.
        if (is_string($referer) && ($referer === $origin || str_starts_with($referer, $origin.'/'))) {
            $path = self::localPage($request, substr($referer, strlen($origin)) ?: '/');
            if ($path !== null) {
                $request->session()->put(self::KEY, $path);
                return $origin.$path;
            }
        }

        $path = self::localPage($request, $request->session()->get(self::KEY));
        return $path === null ? route('home') : $origin.$path;
    }

    private static function localPage(Request $request, mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) > 4096
            || !str_starts_with($value, '/') || str_starts_with($value, '//')
            || preg_match('/[\x00-\x20\x7f\\\\]/', $value)) {
            return null;
        }
        $parts = parse_url($value);
        if ($parts === false || isset($parts['scheme'], $parts['host']) || isset($parts['host']) || isset($parts['fragment'])) {
            return null;
        }
        $decoded = rawurldecode($parts['path'] ?? '');
        if (str_contains($decoded, '//') || preg_match('~(?:^|/)\.{1,2}(?:/|$)|[\x00-\x1f\x7f\\\\]~', $decoded)) {
            return null;
        }

        // Match only named storefront GET routes; exclude cart, checkout, admin,
        // auth callbacks, downloads and API endpoints. Matching does not dispatch.
        $candidate = Request::create($request->getSchemeAndHttpHost().$value, 'GET');
        foreach (self::ROUTES as $name) {
            if (Route::getRoutes()->getByName($name)?->matches($candidate)) {
                return $value;
            }
        }
        return null;
    }
}
