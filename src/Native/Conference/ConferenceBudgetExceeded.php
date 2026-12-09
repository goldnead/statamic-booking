<?php

namespace Goldnead\StatamicBooking\Native\Conference;

use RuntimeException;

/** The time allowed for the immediate attempt after a booking ran out. The queue job tries again. */
class ConferenceBudgetExceeded extends RuntimeException {}
