<?php

namespace Goldnead\StatamicBooking\Http\Resources\Cp;

use Illuminate\Http\Resources\Json\ResourceCollection;
use Statamic\CP\Column;
use Statamic\CP\Columns;
use Statamic\Http\Resources\CP\Concerns\HasRequestedColumns;

class SetupCollection extends ResourceCollection
{
    use HasRequestedColumns;

    protected $columns;

    /** @param array<string, string|null> $fields */
    public function configure(string $prefix, array $fields): static
    {
        $columns = new Columns(collect($fields)->map(fn ($databaseColumn, $field) => Column::make($field)
            ->label(__("statamic-booking::cp.$field"))->sortable($databaseColumn !== null))->values());
        $columns->setPreferred($prefix.'.columns');
        $this->columns = $columns->rejectUnlisted()->values();

        return $this;
    }

    public function toArray($request)
    {
        return $this->collection;
    }

    public function with($request): array
    {
        return ['meta' => ['columns' => $this->visibleColumns()]];
    }
}
