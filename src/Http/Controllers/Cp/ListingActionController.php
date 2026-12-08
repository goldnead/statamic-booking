<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Statamic\Actions\Action;
use Statamic\Http\Controllers\CP\ActionController;

abstract class ListingActionController extends ActionController
{
    abstract protected function model(): Model;

    /** @return list<class-string<Action>> */
    abstract protected function actions(): array;

    public function run(Request $request)
    {
        $data = $request->validate([
            'action' => ['required', 'string'],
            'selections' => ['required', 'array', 'size:1'],
            'values' => ['sometimes', 'array'],
        ]);
        abort_unless(in_array($data['action'], array_map(fn ($action) => $action::handle(), $this->actions()), true), 403);
        $request->merge(['values' => $data['values'] ?? [], 'context' => []]);

        return parent::run($request);
    }

    public function bulkActions(Request $request)
    {
        $request->merge(['context' => []]);

        return parent::bulkActions($request);
    }

    protected function getSelectedItems($items, $context)
    {
        abort_unless($items->isNotEmpty() && $items->every(fn ($id) => (is_int($id) || is_string($id)) && ctype_digit((string) $id)), 422);
        $ids = $items->unique()->values();
        $records = $this->model()->newQuery()->whereKey($ids->all())->get();
        abort_unless($records->count() === $ids->count(), 404);

        return $records;
    }
}
