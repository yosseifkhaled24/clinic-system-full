<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts a route to a doctor account with a linked Doctor record.
 *
 * The role alone is not enough: an account can be promoted to 'doctor'
 * before it is linked, and doctor-scoped data must never be served
 * without a concrete Doctor identity to scope it by.
 */
class DoctorMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user?->isDoctor()) {
            abort(403);
        }

        if (! $user->doctor()->exists()) {
            abort(403, 'Doctor profile is not linked to an account.');
        }

        return $next($request);
    }
}
