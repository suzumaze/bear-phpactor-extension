# QrGraphParity fixture

A small BEAR.Sunday application for `tests/Unit/Tools/QrGraphParity`, with `dump.jsonl` beside it.

`dump.jsonl` is **hand-written** in qr-graph's dump format, version 7
(`docs/schemas/graph/dump.json` of BEAR.QueryRepositoryGraph). It is not real `qr-graph` output: qr-graph is
not a dependency of this repository, and the tests must not need it. It follows what qr-graph's documentation
says each declaration looks like in the dump, including its URI spelling (`blog-posting`, where the extension
lists `blogPosting`).

The tests start from agreement and then perturb the dump in memory, one declaration at a time, so every axis
and each of dump_only, extension_only and differs is exercised against the extension's real output.
