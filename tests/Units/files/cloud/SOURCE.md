# Recorded cloud output

One line of stdout per file, recorded from the engine's cloud modes at engine commit 8e38a77 and
copied byte for byte. Don't edit them: copy the whole set again when the format changes. The
`engine_version` in the documents is a placeholder.

| Files | Written by |
|---|---|
| `receipt.json` | `--cloud --detach` |
| `status-*.json` | `--cloud-status` |
| `document-*.json` | `--cloud --attach` |
| `error-*.json` | any cloud mode, when there is nothing else to write |
