<?php

namespace Goldnead\StatamicBooking\Fieldtypes;

use Statamic\Fields\Fieldtype;

/**
 * A whole number with a unit next to it ("12 hours"). What is stored is a plain integer in the unit the column
 * counts in (`base`): the unit only changes what the editor types and sees. A stored 720 (base minutes) shows as
 * 12 hours; nothing about existing rows or the guest side changes.
 */
final class DurationUnit extends Fieldtype
{
    protected $selectable = false;

    /** Minutes per unit. */
    public const UNITS = ['minutes' => 1, 'hours' => 60, 'days' => 1440, 'weeks' => 10080];

    public function preProcess($data)
    {
        return $this->integer($data);
    }

    public function process($data)
    {
        if ($data === null || $data === '') {
            return null;
        }

        return is_string($data) && preg_match('/^\d+$/D', $data) ? (int) $data : $data;
    }

    public function augment($value)
    {
        return $this->integer($value);
    }

    /** The units the editor can choose, with their size in the unit the column counts in. */
    public function preload()
    {
        $base = self::UNITS[$this->config('base', 'minutes')] ?? 1;
        $allowed = (array) $this->config('units', ['minutes', 'hours', 'days']);

        $units = [];
        foreach (self::UNITS as $unit => $minutes) {
            // A unit smaller than the base would need fractions.
            if (in_array($unit, $allowed, true) && $minutes >= $base) {
                $units[] = ['value' => $unit, 'label' => __('statamic-booking::cp.unit_'.$unit), 'factor' => intdiv($minutes, $base)];
            }
        }

        return ['units' => $units];
    }

    private function integer(mixed $data): ?int
    {
        return $data === null || $data === '' || ! is_numeric($data) ? null : (int) $data;
    }
}
