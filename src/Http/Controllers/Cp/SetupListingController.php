<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Goldnead\StatamicBooking\Http\Resources\Cp\SetupCollection;
use Goldnead\StatamicBooking\Support\Setup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Statamic\Facades\Action;
use Statamic\Http\Controllers\CP\CpController;
use Statamic\Statamic;

abstract class SetupListingController extends CpController
{
    protected const PAGE = '';

    protected const LEAD = '';

    /** @var array<string, string|null> */
    protected const COLUMNS = [];

    protected const ICON = 'calendar';

    abstract protected function model(): Model;

    abstract protected function row(Model $record): array;

    public function index(Request $request)
    {
        $page = static::PAGE;
        $title = __("statamic-booking::cp.$page");
        $model = $this->model();
        if ($setup = Setup::guard($title, $model->getTable())) {
            return $setup;
        }

        $prefix = 'statamic-booking.'.$page;
        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            $query = $model->newQuery();
            $search = $request->query('search');
            if (is_string($search) && trim($search) !== '') {
                $query->where(static::LEAD, 'like', '%'.trim($search).'%');
            }

            $sort = $request->query('sort');
            $column = (is_string($sort) ? static::COLUMNS[$sort] ?? null : null) ?? static::LEAD;
            $rows = $query->orderBy($column, $request->query('order') === 'desc' ? 'desc' : 'asc')->orderBy('id')
                ->paginate(Statamic::cpPerPage($request->get('perPage')))
                ->through(fn ($record) => $this->row($record) + ['actions' => Action::for($record)]);

            return (new SetupCollection($rows))->configure($prefix, static::COLUMNS);
        }

        return Inertia::render('statamic-booking::Setup/Index', [
            'page' => $page,
            'title' => $title,
            'icon' => static::ICON,
            'listingUrl' => cp_route("booking.$page.index"),
            'actionUrl' => cp_route("booking.$page.actions"),
            'createUrl' => cp_route("booking.$page.create"),
            'preferencesPrefix' => $prefix,
            'sortColumn' => static::LEAD,
            'hasAny' => $model->newQuery()->exists(),
        ]);
    }

    protected function saved(): array
    {
        return ['redirect' => cp_route('booking.'.static::PAGE.'.index')];
    }
}
