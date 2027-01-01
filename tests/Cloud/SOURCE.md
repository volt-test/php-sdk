# Where the cloud-e2e group last passed

`CloudE2ETest` starts real runs on a VoltTest API on this machine, through the engine's cloud
modes. It last passed against:

| | |
|---|---|
| Backend | commit `69931e7` |
| Engine (`vendor/bin`) | commit `cb74159`, the commit of release `v2.0.0-beta.1` |
| Load node image | `sha256:9fd10a5a44daa525c01346243f2db4784006f740ea54b3dcd234699b8938bee2` |

Besides the engine, the test itself reads two endpoints of that API, both `GET`:
`/api/v1/runs/{id}/nodes` and `/api/v1/tests/lookup?name=`. The load nodes reach the target at
`http://demo-target:8080`, which serves `/get`, `/post`, `/bearer`, `/cookies`, `/forms/login`,
`/delay/{seconds}`, `/status/{code}` and `/api/products`.
