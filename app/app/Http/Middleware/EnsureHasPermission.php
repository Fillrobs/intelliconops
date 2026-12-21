<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureHasPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        foreach ($permissions as $permission) {
            if ($request->user()?->hasPermission($permission)) {
                return $next($request);
            }
        }

        abort(403, 'This action is not authorised.');
    }
}
