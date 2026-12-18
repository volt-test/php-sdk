<?php

namespace VoltTest;

/**
 * Which value an extractor takes when its path finds several, or a list. Pass it as pick: to
 * Step::extractJson().
 *
 * Example: $step->extractJson('product_id', 'items[*].id', pick: Pick::Random)
 */
enum Pick: string
{
    /** One of the values, chosen at random. */
    case Random = 'random';

    /** The first value. A [*] path without pick: also takes the first. */
    case First = 'first';

    /** The last value. */
    case Last = 'last';

    /** Every value, as a JSON list such as [1,2,3]. */
    case All = 'all';
}
