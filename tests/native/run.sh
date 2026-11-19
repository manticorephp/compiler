#!/usr/bin/env bash
# Native backend cases: compile each with bin/manticore --backend=native, diff vs expected/ (php's output).
#   [MC=compiler] bash tests/native/run.sh [--asm] [--linux] [--arch arm64|x86_64] [-j N] [-k substr]
#   -j N: compile each case with -j N (parallel selection, cache.md); the compile cache follows MANTICORE_OBJ_CACHE_DIR / NBE_CACHE=0
#   default: our encoder + Mach-O writer;  --asm: text assembly assembled by cc (cross-checks the encoder)
#   --linux: cross-compile every case to a Linux arm64 object (ELF writer, or GNU as text with --asm) on this host,
#            then link and run the whole batch in the lima VM `docker` ($LIMA_VM; needs `cc` there) in one
#            `limactl shell` call; the repo (and so the work dir under it) must be mounted at the same path.
#   --arch x86_64: the x86_64 backend. On macOS the binaries link with `cc -arch x86_64` and run under Rosetta 2;
#            with --linux the VM links with $X64_CC (default x86_64-linux-gnu-gcc) and runs each binary through
#            $X64_RUN (default `qemu-x86_64 -L /usr/x86_64-linux-gnu`): apt gcc-x86-64-linux-gnu libc6-dev-amd64-cross qemu-user.
#            A case whose FFI bindings name a library links with its <name>.ldflags (preg_*: -lpcre2-8; the VM needs
#            libpcre2-dev, and for x86_64 libpcre2-8.so* of the amd64 package under /usr/x86_64-linux-gnu/lib).
# stdout is compared alone against expected/<name>.out. Optional sidecars: expected/<name>.rc (exit code, default 0)
# Paths: the case directory is rewritten to CASES/ in the output (a var_dump string length before it to N); store expected/ that way.
# and expected/<name>.err (the binary's stderr, verbatim — the uncaught-exception line is the LLVM binary's, not php's).
# A case with a `// @nbe-check` line compiles with NBE_CHECK=1 (the runtime asserts it exercises) in every mode.
set -u
# one front-end round: a helper the static stdlib demand (Compile\Native\Routes) misses fails the compile (stdlib.md §1)
export NBE_ROUNDS=${NBE_ROUNDS:-1}
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
asm=; linux=; filter=; arch=; jobs=
while [ $# -gt 0 ]; do
  case $1 in --asm) asm=--emit-asm ;; --linux) linux=1 ;; --arch) arch="--arch $2"; shift ;; -j) jobs="-j $2"; shift ;; -k) filter=$2; shift ;; esac; shift
done
if [ -n "$linux" ]; then tmp=$(mktemp -d "$root/.nbe-linux.XXXXXX"); else tmp=$(mktemp -d); fi
trap 'rm -rf "$tmp"' EXIT
pass=0; fail=0
names=()
for src in "$root"/tests/native/cases/*.php; do
  name=$(basename "$src" .php)
  [ -n "$filter" ] && [[ $name != *$filter* ]] && continue
  chk=${NBE_CHECK:-}; grep -q '^// @nbe-check' "$src" && chk=1
  if [ -n "$linux" ]; then
    ext=o; [ -n "$asm" ] && ext=s
    # a case whose FFI bindings name a library (preg_*: pcre2-8) gets <out>.ldflags beside the object
    if ! NBE_CHECK=$chk "$mc" compile --backend=native --os linux $arch $jobs $asm --quiet "$src" -o "$tmp/$name.$ext" 2> "$tmp/$name.cerr"; then
      echo "FAIL $name (compile): $(tail -3 "$tmp/$name.cerr")"; fail=$((fail+1)); continue
    fi
    names+=("$name"); continue
  fi
  if ! NBE_CHECK=$chk "$mc" compile --backend=native $arch $jobs $asm --quiet "$src" -o "$tmp/$name" 2> "$tmp/$name.cerr"; then
    echo "FAIL $name (compile): $(tail -3 "$tmp/$name.cerr")"; fail=$((fail+1)); continue
  fi
  { "$tmp/$name" > "$tmp/$name.out" 2> "$tmp/$name.err"; echo $? > "$tmp/$name.rc"; } 2> /dev/null
  names+=("$name")
done
if [ -n "$linux" ] && [ ${#names[@]} -gt 0 ]; then
  # the mount is read-only: build and run in a VM-local dir, stream the results back as a tar
  vmcc=cc; vmrun=; vmtime=20
  if [ "$arch" = "--arch x86_64" ]; then vmcc=${X64_CC:-x86_64-linux-gnu-gcc}; vmrun=${X64_RUN:-qemu-x86_64 -L /usr/x86_64-linux-gnu}; vmtime=180; fi
  cat > "$tmp/vm.sh" <<VM
w=\$(mktemp -d); trap 'rm -rf "\$w"' EXIT
cp "$tmp"/*.o "$tmp"/*.s "$tmp"/*.ldflags "\$w" 2>/dev/null; cd "\$w"
for n in ${names[*]}; do
  f=\$n.o; [ -f \$n.s ] && f=\$n.s
  if ! $vmcc \$f -o \$n.bin \$(cat \$f.ldflags 2>/dev/null) 2> \$n.lerr; then echo 255 > \$n.rc; : > \$n.out; : > \$n.err; continue; fi
  timeout $vmtime $vmrun ./\$n.bin > \$n.out 2> \$n.err; echo \$? > \$n.rc
  sed -i "/^qemu: uncaught target signal/d" \$n.err  # qemu-user reports a guest killed by a signal
done
tar cf - *.out *.err *.rc *.lerr 2>/dev/null
VM
  limactl shell "${LIMA_VM:-docker}" -- bash "$tmp/vm.sh" | tar xf - -C "$tmp" || { echo "FAIL: lima VM run"; exit 1; }
fi
for name in ${names[@]+"${names[@]}"}; do
  # checkout-independent: the case directory prints as CASES/ (and a var_dump'd path's length as N); expected/ is stored so
  sed -i '' -e "s#$root/tests/native/cases/#CASES/#g" -e 's#string([0-9]*) "\([^"]*\)CASES/#string(N) "\1CASES/#g' "$tmp/$name.out" "$tmp/$name.err" 2>/dev/null
  rc=$(cat "$tmp/$name.rc")
  want_rc=0; [ -f "$root/tests/native/expected/$name.rc" ] && want_rc=$(tr -d '[:space:]' < "$root/tests/native/expected/$name.rc")
  ok=1
  diff -q "$tmp/$name.out" "$root/tests/native/expected/$name.out" > /dev/null || ok=0
  [ "$rc" = "$want_rc" ] || ok=0
  if [ -f "$root/tests/native/expected/$name.err" ]; then
    diff -q "$tmp/$name.err" "$root/tests/native/expected/$name.err" > /dev/null || ok=0
  fi
  if [ $ok = 1 ]; then
    pass=$((pass+1))
  else
    echo "FAIL $name (rc $rc, want $want_rc)"; diff "$tmp/$name.out" "$root/tests/native/expected/$name.out" | head -10
    [ -f "$root/tests/native/expected/$name.err" ] && diff "$tmp/$name.err" "$root/tests/native/expected/$name.err" | head -5
    [ -f "$tmp/$name.lerr" ] && head -5 "$tmp/$name.lerr"
    fail=$((fail+1))
  fi
done
echo "native: $pass passed, $fail failed"
[ $fail -eq 0 ]
