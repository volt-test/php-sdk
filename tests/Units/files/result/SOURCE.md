# Source

Two results of the real 2.0 engine: the exact stdout of the public `v2.0.0-preview.3` binary
(engine commit `501c158`). Nothing was edited.

| File | What happened |
|---|---|
| `completed.json` | The run ended by itself and is not passed: `error_rate < 1%`, `iterations > 1000` and both status checks failed. |
| `aborted.json` | `error_rate < 1%` ended the run after a second. |

## To record them again

Run this test once with `$abort = false` and once with `$abort = true`:

```php
$test = VoltTest::create('Shop')
    ->target('https://localhost:18443')
    ->tls(insecureSkipVerify: true)
    ->histograms()
    ->load(Load::rate(rate: 40, duration: $abort ? '20s' : '3s', preallocatedVirtualUsers: 2, maxVirtualUsers: 3, stopGrace: '0s'))
    ->thresholds($abort
        ? [Threshold::make('error_rate < 1%')->abortOnFail(delay: '1s'), 'rps > 1']
        : ['p95 < 2s', 'error_rate < 1%']);

$buyer = $test->scenario('Buyer')->thresholds(['iterations > 1000']);
$buyer->step('Open the cart')->get('/basket')
    ->extractJson('items', 'items')
    ->checkStatus(200, name: 'cart opens')
    ->checkJson('items', 2, name: 'has two items', onFail: OnFail::Record);
$buyer->step('Pay')->get('/basket')
    ->onlyIf('items > 0')
    ->checkStatus(200, name: 'paid')
    ->thresholds(['p95 < 1s']);

file_put_contents($abort ? 'aborted.json' : 'completed.json', $test->run()->toJson() . "\n");
```

The server speaks HTTP/2 over TLS. `/basket` answers every 3rd request itself and redirects the
others to `/cart`. An answer takes 3 to 60 ms and is `{"items":2}`; every 7th is a 500 instead, and
every 5th is an empty cart, `{"items":0}`.

Some requests of "Pay" fail before they are sent, 15 in `completed.json`. After a 500, `items` is
not set, so `onlyIf('items > 0')` ends in an expression error, and the engine counts the request as
failed. That is expected, not a mistake in the recording.

A wrong or swapped key in the SDK shows only when the numbers differ, so check these before you
replace a file:

- `completed.json`, step "Pay": `total_requests`, `successful_requests`, `failed_requests`,
  `skipped`, `redirects` and `http2_requests` all differ, and none is 0.
- `completed.json`, summary: `iterations`, `dropped_iterations` and `interrupted_iterations` differ
  and none is 0, and the longest `tls_handshaking` and `connecting` times are not 0.
- `aborted.json`: `abort_reason.thresholds` has one entry, and its `actual` differs from the same
  threshold's in `thresholds`.

Then write the new numbers into `RecordedResultTest` from the JSON, not from what the SDK read.
