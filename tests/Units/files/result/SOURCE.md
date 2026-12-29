# Source

Everything here comes from the public `v2.0.0-preview.3` binary (engine commit `501c158`). The
results are its exact stdout; nothing was edited.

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

## `printed/`: results and the text `run()` prints for them

Each `.txt` is what `ResultText::of()` gives for the `.json` next to it. After a change of the text,
write the `.txt` files again and read each one before you commit it.

The test is named `Checkout`, has 5 virtual users in the scenario `Buyer` and runs for 2 or 3
seconds against a local shop that answers in 3 to 28 ms. What differs:

| File | The test |
|---|---|
| `passed` | three steps that all answer 200 |
| `limit` | `p95 < 100ms`, and a page that takes up to 180 ms |
| `some-failed` | "Pay" answers about every 8th request with 500 |
| `only-counted` | `checkBodyContains('Welcome back')`, which the page never has |
| `server-down` | nothing listens on the port |
| `server-down-errors-allowed` | the same with two steps and `error_rate <= 100%` |
| `no-answer` | "Pay" gets no answer, so its requests end after 30 s |
| `cut-off` | the same with `stopGrace: '1s'` |
| `nothing-finished` | only "Pay", with `stopGrace: '0s'` |
| `stopped-early` | "Pay" always answers 500, and `error_rate < 10%` ends the run after a second |
| `ctrl-c` | the engine got a SIGINT after 3 of 20 seconds |
| `rate` | 200 iterations a second, with 2 virtual users |
| `once` | no load, so one iteration |
| `many` | `Black Friday`: 6 scenarios with 6 steps and a limit each, 60 virtual users |

## `error-texts.json`: error texts

For each kind of failed request, `engine` is the `message` the engine wrote in `errors`, and
`printed` is what is left of it in the printed text. Only the step's name was changed, to `Pay`.

Each request had a password and a query with `token=tok3n`, a `: ` and a `#fragment` in its address,
and once more a plain address. The last ones each have another address. The server gave each of the wrong answers on its own port: no answer,
a reset, half a body, an answer that is not HTTP, and so on.
