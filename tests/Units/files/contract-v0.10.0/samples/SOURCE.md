# Source

Copied byte for byte from `samples/` of
[volt-test/contract](https://github.com/volt-test/contract) at tag `v0.10.0`
(commit `959348c`). Nothing was edited.

The samples were recorded on engine 1.2.2, before the public preview. See
`samples/README.md` in the contract repository for how each run was made.

To check a copy:

```sh
git -C <contract checkout> show v0.10.0:samples/passed/result.json | cmp - passed/result.json
```
