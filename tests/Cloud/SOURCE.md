# Where the cloud-e2e group last passed

`CloudE2ETest` starts real runs on a VoltTest API on this machine, through the engine's cloud
modes. It last passed against:

| | |
|---|---|
| Backend | commit `ea4a94b` |
| Engine (`vendor/bin`, release `v2.0.0-preview.2`) | commit `8e38a77` |
| Load node image | `sha256:f9eed9f56a87d21948b275e1065c14900671e4e046b950962f50b7c1784c3b90` |

Besides the engine, the test itself reads two endpoints of that API, both `GET`:
`/api/v1/runs/{id}/nodes` and `/api/v1/tests/lookup?name=`. The load nodes reach the target at
`http://demo-target:8080`, which serves `/get`, `/post`, `/bearer`, `/delay/{seconds}`,
`/status/{code}` and `/api/products`.
