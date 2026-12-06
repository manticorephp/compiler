# Native backend benchmarks

The rows of the performance tables in `docs/design/native/inliner.md` and `objects.md`.

    bash tests/native/bench/run.sh --o2 /path/to/llvm/bin/manticore

Each case is compiled with `bin/manticore compile --backend=native` (or `$MC`), its output compared with php,
and timed best of 5 (`-n`). With `--o2`, it is also built with that compiler's `compile -O2`. The machine's load
average matters: quote it with the numbers.
