# Upgrading from 1.x to 2.0

This lists the 1.x calls that changed in 2.0 so far; the full table comes before 2.0.0.

| 1.x | 2.0 |
|---|---|
| `->validateStatus('ok', 200)` | `->checkStatus(200, name: 'ok')` |
| `->extractFromJson('token', 'data.token')` | `->extractJson('token', 'data.token')` |
| `->extractFromHeader('sid', 'X-Session-Id')` | `->extractHeader('sid', 'X-Session-Id')` |
| `->extractFromCookie('session', 'PHPSESSID')` | `->extractCookie('session', 'PHPSESSID')` |
| `->extractFromRegex('csrf', 'name="_token" value="([^"]+)"')` | `->extractRegex('csrf', 'name="_token" value="([^"]+)"')`, an RE2 pattern without `/…/` delimiters |
| `->extractFromHtml('id', 'a.product', 'data-id')` | `->extractHtml('id', 'a.product', attribute: 'data-id')` |

In 2.0 a failed status check fails the run unless you pass `onFail: OnFail::Record`.

In `extractJson()` the `$.` in front of the path is optional, so `'data.token'` and `'$.data.token'` are the same path, and `'[0].id'` reads the first element of a response that is a list.

A JSON path with chained indexes such as `'rows[0][1]'`, which 1.x accepted, is now refused, as the definition format requires.

Extractor errors are now `ConfigException` (a `VoltTestException`), thrown when you call the method; `InvalidJsonPathException` and `InvalidRegexException` are gone.
