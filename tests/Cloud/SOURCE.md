# Where the cloud-e2e group last passed

`CloudE2ETest` starts real runs on a VoltTest API on this machine, through the engine's cloud
modes. It last passed against:

| | |
|---|---|
| Backend | commit `3e6f11d` |
| Engine (`vendor/bin`, release `v2.0.0-preview.3`) | commit `501c158` |
| Load node image | `sha256:dc67833612196b90b0724d8771ca7cbe134d18722b270fabbf7a47d9c830b45d` |

Besides the engine, the test itself reads two endpoints of that API, both `GET`:
`/api/v1/runs/{id}/nodes` and `/api/v1/tests/lookup?name=`. The load nodes reach the target at
`http://demo-target:8080`, which serves `/get`, `/post`, `/bearer`, `/cookies`, `/forms/login`,
`/delay/{seconds}`, `/status/{code}` and `/api/products`.
