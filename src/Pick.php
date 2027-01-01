<?php

namespace VoltTest;

/**
 * Which value an extractor takes when it finds several, or a JSON list. Pass it as `pick:` to
 * Step::extractJson(), extractRegex() or extractHtml(); header and cookie extractors read one value and
 * don't take it.
 *
 * Example: $step->extractJson('product_id', 'items[*].id', pick: Pick::Random)
 * Example: $step->extractHtml('product_url', 'a.product', attribute: 'href', pick: Pick::Last)
 */
enum Pick: string
{
    /** One of the values, chosen at random. */
    case Random = 'random';

    /** The first value. A `[*]` path without `pick:` also takes the first. */
    case First = 'first';

    /** The last value. */
    case Last = 'last';

    /** Every value, as a JSON list such as [1,2,3]. */
    case All = 'all';
}
