<?php

namespace App\Vito\Plugins\Wrklst\VitoWordpressOverview\SiteFeatures;

use App\SiteFeatures\Action;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Jobs\InspectSiteJob;
use Illuminate\Http\Request;

class CheckNow extends Action
{
    public function name(): string
    {
        return 'Check now';
    }

    public function active(): bool
    {
        return true;
    }

    public function handle(Request $request): void
    {
        app(SchemaManager::class)->ensureInstalled();

        InspectSiteJob::start($this->site);

        $request->session()->flash('success', 'The WordPress versions of this site are being checked. Open the WordPress Overview to see the result.');
    }
}
