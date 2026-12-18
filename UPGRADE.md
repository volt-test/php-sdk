# Upgrading from 1.x to 2.0

This lists the 1.x calls that changed in 2.0 so far; the full table comes before 2.0.0.

| 1.x | 2.0 |
|---|---|
| `->validateStatus('ok', 200)` | `->checkStatus(200, name: 'ok')` |

In 2.0 a failed status check fails the run unless you pass `onFail: OnFail::Record`.
