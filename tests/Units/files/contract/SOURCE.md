# Source

Copied byte for byte from [volt-test/contract](https://github.com/volt-test/contract) at tag
`v0.15.2` (commit `63b8051`). Nothing was edited.

| Here | In the contract |
|---|---|
| `README.md` | `README.md`, the contract's own README |
| `schema/test-definition.schema.json` | the same path |
| `samples/**` | the same path, without `samples/README.md` |
| every other `*.json` | `testdata/v2/valid/`, every file |

To check a copy:

```sh
git -C <contract checkout> show v0.15.2:samples/passed/result.json | cmp - samples/passed/result.json
```

The samples were recorded on engine 1.2.2, before the public preview; `samples/README.md` in the
contract says how. Results of a real 2.0 engine are in `../result`.

Some tests also hold vectors copied by hand from the contract's `thresholds/parser_test.go`,
`definition/check_test.go` and `definition/selector_test.go`. Compare those files too when you copy
a newer tag.
