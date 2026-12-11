<?php

namespace App\Vito\Plugins\Wrklst\VitoWordpressOverview\SiteFeatures;

use App\DTOs\DynamicForm;
use App\SiteFeatures\Action;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Support\StatusForm;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Urls;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Inertia\Inertia;

class OpenOverview extends Action
{
    public function name(): string
    {
        return 'Status';
    }

    public function active(): bool
    {
        return true;
    }

    public function form(): ?DynamicForm
    {
        return StatusForm::forSite($this->site);
    }

    public function handle(Request $request): void
    {
        throw new HttpResponseException(Inertia::location(Urls::inVito()));
    }
}
