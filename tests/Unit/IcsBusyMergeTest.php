<?php

namespace Goldnead\StatamicBooking\Tests\Unit;

use Goldnead\StatamicBooking\Native\Feeds\IcsBusy;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class IcsBusyMergeTest extends TestCase
{
    #[Test]
    public function spans_that_touch_are_one_span_and_spans_with_a_gap_stay_two(): void
    {
        $this->assertSame(
            [['2026-12-08T09:00:00+00:00', '2026-12-08T11:00:00+00:00'], ['2026-12-08T12:00:00+00:00', '2026-12-08T13:00:00+00:00']],
            IcsBusy::merge([
                ['2026-12-08T10:00:00+00:00', '2026-12-08T11:00:00+00:00'],
                ['2026-12-08T09:00:00+00:00', '2026-12-08T10:00:00+00:00'],
                ['2026-12-08T12:00:00+00:00', '2026-12-08T13:00:00+00:00'],
            ]),
        );
    }
}
