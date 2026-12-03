<?php

namespace App\Http\Middleware;

use App\Support\Scope;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stores the site picker's choice (?scope=install:3 or ?scope=site:12, empty for all) in the session,
 * then redirects to the same URL without it. Other query parameters (such as ?list=never) are kept,
 * so a link can open a page already narrowed to one site.
 */
class ApplyScope
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->query->has('scope')) {
            $scope = Scope::parse((string) $request->query('scope'));
            $request->session()->put(Scope::SESSION_KEY, $scope->value());

            return redirect()->to($request->fullUrlWithoutQuery('scope'));
        }

        return $next($request);
    }
}
