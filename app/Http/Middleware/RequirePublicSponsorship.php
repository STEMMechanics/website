<?php

namespace App\Http\Middleware;

use App\Support\SponsorshipVisibility;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePublicSponsorship
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if(SponsorshipVisibility::isHidden(), 404);

        return $next($request);
    }
}
