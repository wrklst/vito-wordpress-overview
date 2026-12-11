<?php

namespace App\Vito\Plugins\Wrklst\VitoWordpressOverview\ServerFeatures;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\ServerFeatures\Action;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Urls;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Inertia\Inertia;

class OpenOverview extends Action
{
    public function name(): string
    {
        return 'Open overview';
    }

    public function active(): bool
    {
        return true;
    }

    public function form(): ?DynamicForm
    {
        return DynamicForm::make([
            DynamicField::make('open_overview')
                ->alert()
                ->label('WordPress Overview')
                ->description('Lists the WordPress sites of all your servers with their core, plugin and theme versions.')
                ->link('Open overview', Urls::index()),
        ]);
    }

    public function handle(Request $request): void
    {
        throw new HttpResponseException(Inertia::location(Urls::index()));
    }
}
