<?php
declare(strict_types=1);
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** One local owner, read-only API. The CLI keeps its existing storage contract. */
final class RequireApiToken
{
    public function handle(Request $request, Closure $next)
    {
        $expected = config('api.token');
        if (!is_string($expected) || strlen($expected) < 32) {
            return response()->json(['error' => 'Configure o token de acesso local.'], 503);
        }
        // Require exactly one complete Bearer credential rather than extracting
        // a substring from a malformed or comma-joined Authorization header.
        $headers = $request->headers->all('authorization');
        if (count($headers) !== 1 ||
            preg_match('/\ABearer +([^\s,]+)\z/i', $headers[0], $matches) !== 1 ||
            !hash_equals($expected, $matches[1])) {
            return response()->json(['error' => 'Acesso não autorizado.'], 401)->header('WWW-Authenticate', 'Bearer');
        }
        return $next($request)->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
    }
}
