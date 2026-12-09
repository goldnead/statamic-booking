<?php

namespace Goldnead\StatamicBooking\Fieldtypes;

use Statamic\Fields\Fieldtype;

/** Picks whose hours the availability screen shows. A visit, not a value: it saves nothing and is never submitted. */
final class HostSwitcher extends Fieldtype
{
    protected $selectable = false;
}
