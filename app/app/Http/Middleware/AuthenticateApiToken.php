<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;

class AuthenticateApiToken
{
    /**
     * Authenticate the request using a Bearer token from the Authorization header.
     *
     * The authenticated user is set on the guard but no session/cookie is
     * started — this middleware is for stateless API access only.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $header = $request->header('Authorization', '');
        $raw = str_starts_with($header, 'Bearer ') ? substr($header, 7) : null;

        if (! $raw) {
            return response()->json(['message' => 'Missing Bearer token.'], 401);
        }

        $hashed = ApiToken::hashToken($raw);
        $token = ApiToken::where('token', $hashed)->first();

        if (! $token || $token->isExpired()) {
            return response()->json(['message' => 'Invalid or expired token.'], 401);
        }

        if (! $token->user?->active) {
            return response()->json(['message' => 'This user account is inactive.'], 403);
        }

        // Set the authenticated user for this request
        auth()->setUser($token->user);
        $token->touchLastUsed();

        // Attach the token model so controllers can inspect permissions
        $request->attributes->set('api_token', $token);

        return $next($request);
    }
}
