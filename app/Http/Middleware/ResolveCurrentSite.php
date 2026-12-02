<?php

namespace App\Http\Middleware;

use App\Models\CitySubsite;
use App\Models\HostedSiteProfile;
use App\Services\Site\CitySubsiteResolver;
use App\Services\Site\HostedSiteResolver;
use App\Support\Site\CurrentSite;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveCurrentSite
{
    public function __construct(
        private readonly HostedSiteResolver $resolver,
        private readonly CitySubsiteResolver $citySubsiteResolver,
        private readonly CurrentSite $currentSite,
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $hostname = (string) $request->attributes->get('normalized_host', '');
        if ($this->resolver->isPrimaryHost($hostname)) {
            $this->currentSite->setPrimary($hostname);
            $request->attributes->set('current_site', $this->currentSite);

            return $next($request);
        }

        $profile = $this->resolver->findHostedProfile($hostname);
        if ($profile instanceof HostedSiteProfile) {
            $this->currentSite->setHosted($profile);
            $request->attributes->set('current_site', $this->currentSite);

            return $next($request);
        }

        $citySubsite = $this->citySubsiteResolver->findByHostname($hostname);
        if ($citySubsite instanceof CitySubsite) {
            $this->currentSite->setCitySubsite($citySubsite);
            $request->attributes->set('current_site', $this->currentSite);

            return $next($request);
        }

        abort(404);
    }
}
