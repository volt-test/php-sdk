# Source

Each file is what the `v2.0.0-beta.1` engine wrote to stderr during one run, a line per event, with
the seconds since its start in front. Only the per-scenario numbers and the percentiles of the
windows were taken out.

| File | The test, named `Checkout` |
|---|---|
| `run-once-teardown` | a `runOnce()` and a `teardown()` scenario of 2.5 s each around a load of 2 users for 4 s |
| `quick-run-once` | a `runOnce()` scenario of under a millisecond, then 2 users for 2 s |
| `waiting` | 3 users for 2 s on a page that takes 4.5 s, `stopGrace: '6s'` |
| `scenario-loads` | two scenarios with their own load: 2 users for 2 s, and 3 users for 3 s on a slow page |
| `users-leave` | the same with 2 s each: 2 users on a page of 1.5 s, and 1 user on a page of 5.5 s |
| `stages` | 0 to 4 users and back to 0 within 4 s, on a page that takes 0.7 s |
| `no-duration` | 5 users that run the scenario once, on a page that takes 3.5 s |
| `limit` | `Threshold::make('error_rate < 10%')->abortOnFail()` and a page that always answers 500, with a `teardown()` scenario |
| `ctrl-c` | 5 users for 4 s, and a SIGINT after 3 s |
| `cloud` | `--attach` to a run that starts, runs and ends, on a local stand-in for the cloud |
| `cloud-already-running` | the same for a run that was running already |
| `cloud-ctrl-c` | the same with a SIGINT while the run runs |
