#!/usr/bin/env bash
# Native backend cases: compile each with bin/manticore --backend=native, diff vs expected/ (php's output).
#   [MC=compiler] bash tests/native/run.sh [--asm] [--linux] [--arch arm64|x86_64] [-j N] [-P N] [-k substr]
#   -P N: compile and run N cases at once (default: all cores; -P 1 = serial). tools/native_gate.sh runs the mode matrix.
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
# and expected/<name>.err (the binary's stderr, verbatim — the uncaught-exception line is the LLVM binary's, not php's).
# Paths: the case directory is rewritten to CASES/ in the output (a var_dump string length before it to N); store expected/ that way.
# A case with a `// @nbe-check` line compiles with NBE_CHECK=1 (the runtime asserts it exercises) in every mode.
# A full host run (no -k / --linux / --arch) ends with tests/native/scaling.sh, the compile-scaling guard (NBE_SCALING=0 skips it).
# A case with a `// @nbe-openssl` line (its reach links OpenSSL: fwrite, sockets) is skipped by `--arch x86_64` on macOS.
set -u
# one front-end round: a helper the static stdlib demand (Compile\Native\Routes) misses fails the compile (stdlib.md §1)
export NBE_ROUNDS=${NBE_ROUNDS:-1}
# the cell soundness net (CellVerify) is opt-in for normal compiles; every test compile runs it
export NBE_CELL_VERIFY=${NBE_CELL_VERIFY:-1}
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
asm=; linux=; filter=; arch=; jobs=; par=$(sysctl -n hw.ncpu 2>/dev/null || nproc)
while [ $# -gt 0 ]; do
  case $1 in --asm) asm=--emit-asm ;; --linux) linux=1 ;; --arch) arch="--arch $2"; shift ;; -j) jobs="-j $2"; shift ;;
    -P) par=$2; shift ;; -k) filter=$2; shift ;; esac; shift
done
if [ -n "$linux" ]; then tmp=$(mktemp -d "$root/.nbe-linux.XXXXXX"); else tmp=$(mktemp -d); fi
trap 'rm -rf "$tmp"' EXIT
# one case: compile (and run, on this host); a failed compile leaves <name>.cfail
one() {
  local name=$1 src="$root/tests/native/cases/$1.php" chk=${NBE_CHECK:-} out ext=o ud=
  grep -q '^// @nbe-check' "$src" && chk=1
  grep -q '^// @allow-undefined-traps' "$src" && ud=--allow-undefined-traps
  # a case whose reach the one-round static stdlib demand misses (lazy ghosts reach ReflectionClass: preg_match_all, str_getcsv, opendir ...) compiles with two rounds
  grep -q '^// @nbe-rounds' "$src" && export NBE_ROUNDS=2
  # a case of the method-name table with few classes (docs/design/native/name-tables.md): every cell-called name takes it
  grep -q '^// @nbe-mtab-all' "$src" && export NBE_MTAB_MIN=1
  # a case of the property-name table (name-tables.md stage 2) with few classes
  grep -q '^// @nbe-ptab-all' "$src" && export NBE_PTAB_MIN=1
  if [ -n "$linux" ]; then
    [ -n "$asm" ] && ext=s
    # a case whose FFI bindings name a library (preg_*: pcre2-8) gets <out>.ldflags beside the object
    NBE_CHECK=$chk "$mc" compile --backend=native --os linux $arch $jobs $asm $ud --quiet "$src" -o "$tmp/$name.$ext" 2> "$tmp/$name.cerr" \
      || touch "$tmp/$name.cfail"
    return
  fi
  if ! NBE_CHECK=$chk "$mc" compile --backend=native $arch $jobs $asm $ud --quiet "$src" -o "$tmp/$name" 2> "$tmp/$name.cerr"; then
    touch "$tmp/$name.cfail"; return
  fi
  { "$tmp/$name" > "$tmp/$name.out" 2> "$tmp/$name.err"; echo $? > "$tmp/$name.rc"; } 2> /dev/null
}
export -f one; export root mc linux asm arch jobs tmp
all=()
for src in "$root"/tests/native/cases/*.php; do
  name=$(basename "$src" .php)
  [ -n "$filter" ] && [[ $name != *$filter* ]] && continue
  # a case whose reach links OpenSSL (any stream / socket write) cannot link for x86_64 on an arm64 Mac: no x86_64 libssl
  if [ -z "$linux" ] && [ "$arch" = "--arch x86_64" ] && grep -q '^// @nbe-openssl' "$src"; then echo "skip $name (OpenSSL, Rosetta)"; continue; fi
  all+=("$name")
done
pass=0; fail=0
[ ${#all[@]} -gt 0 ] && printf '%s\n' "${all[@]}" | xargs -P "$par" -I{} bash -c 'one "$1"' _ {}
names=()
for name in ${all[@]+"${all[@]}"}; do
  if [ -f "$tmp/$name.cfail" ]; then
    echo "FAIL $name (compile): $(tail -3 "$tmp/$name.cerr")"; fail=$((fail+1)); continue
  fi
  names+=("$name")
done
if [ -n "$linux" ] && [ ${#names[@]} -gt 0 ]; then
  # the mount is read-only: build and run in a VM-local dir, stream the results back as a tar
  vmcc=cc; vmrun=; vmtime=20; vmpar=$par
  if [ "$arch" = "--arch x86_64" ]; then vmcc=${X64_CC:-x86_64-linux-gnu-gcc}; vmrun=${X64_RUN:-qemu-x86_64 -L /usr/x86_64-linux-gnu}; vmtime=180; fi
  cat > "$tmp/vm.sh" <<VM
w=\$(mktemp -d); trap 'rm -rf "\$w"' EXIT
cp "$tmp"/*.o "$tmp"/*.s "$tmp"/*.ldflags "\$w" 2>/dev/null; cd "\$w"
vmone() {
  n=\$1; f=\$n.o; [ -f \$n.s ] && f=\$n.s
  if ! $vmcc \$f -o \$n.bin \$(cat \$f.ldflags 2>/dev/null) 2> \$n.lerr; then echo 255 > \$n.rc; : > \$n.out; : > \$n.err; return; fi
  timeout $vmtime $vmrun ./\$n.bin > \$n.out 2> \$n.err; echo \$? > \$n.rc
  sed -i "/^qemu: uncaught target signal/d" \$n.err  # qemu-user reports a guest killed by a signal
}
export -f vmone
printf '%s\n' ${names[*]} | xargs -P $vmpar -I{} bash -c 'vmone "\$1"' _ {} 2>/dev/null
tar cf - *.out *.err *.rc *.lerr 2>/dev/null
VM
  limactl shell "${LIMA_VM:-docker}" -- bash "$tmp/vm.sh" | tar xf - -C "$tmp" || { echo "FAIL: lima VM run"; exit 1; }
fi
for name in ${names[@]+"${names[@]}"}; do
  # checkout-independent: the case directory prints as CASES/ (and a var_dump'd path's length as N); expected/ is stored so
  sed -i '' -e "s#$root/tests/native/cases/#CASES/#g" -e 's#string([0-9]*) "\([^"]*\)CASES/#string(N) "\1CASES/#g' "$tmp/$name.out" "$tmp/$name.err" 2>/dev/null
  rc=$(cat "$tmp/$name.rc" 2>/dev/null || echo missing)
  want_rc=0; [ -f "$root/tests/native/expected/$name.rc" ] && want_rc=$(tr -d '[:space:]' < "$root/tests/native/expected/$name.rc")
  ok=1
  diff -q "$tmp/$name.out" "$root/tests/native/expected/$name.out" > /dev/null 2>&1 || ok=0
  [ "$rc" = "$want_rc" ] || ok=0
  if [ -f "$root/tests/native/expected/$name.err" ]; then
    diff -q "$tmp/$name.err" "$root/tests/native/expected/$name.err" > /dev/null 2>&1 || ok=0
  fi
  if [ $ok = 1 ]; then
    pass=$((pass+1))
  else
    echo "FAIL $name (rc $rc, want $want_rc)"; diff "$tmp/$name.out" "$root/tests/native/expected/$name.out" 2>&1 | head -10
    [ -f "$root/tests/native/expected/$name.err" ] && diff "$tmp/$name.err" "$root/tests/native/expected/$name.err" | head -5
    [ -f "$tmp/$name.lerr" ] && head -5 "$tmp/$name.lerr"
    fail=$((fail+1))
  fi
done
echo "native: $pass passed, $fail failed"
# the compile-scaling guard (scaling.sh, ~35 s): a full host run only — not with -k, --linux, a foreign arch or NBE_SCALING=0
scal=0
if [ -z "$filter" ] && [ -z "$linux" ] && [ -z "$arch" ] && [ "${NBE_SCALING:-1}" != 0 ]; then
  MC="$mc" bash "$root/tests/native/scaling.sh" || scal=1
fi
dyn=0
if [ -z "$filter" ] && [ -z "$linux" ] && [ -z "$arch" ] && [ "${NBE_SCALING:-1}" != 0 ]; then
  MC="$mc" bash "$root/tests/native/dyn_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/arm_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/loop_addr_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/dyn_share_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/dyn_prelude_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/dyn_lazy_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/cell_share_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/cell_share_meth_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/mtab_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/ptab_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/cell_share_foreach_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/const_array_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/unser_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/raise_out_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/lsb_closure_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/icf_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/cell_call_share_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/cid_switch_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/trace_call_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/site_pad_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/hold_args_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/pad_merge_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/adr_fold_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/spill_share_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/cid_in_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/rtramp_arg_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/read_scope_share_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/lsb_static_class_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/ocmp_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/magic_share_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/spill_move_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/prop_type_raise_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/mtab_call_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/rebound_dyn_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/raise_parts_size.sh" || dyn=1
  MC="$mc" bash "$root/tests/native/dyn_switch_size.sh" || dyn=1
fi
[ $fail -eq 0 ] && [ $scal -eq 0 ] && [ $dyn -eq 0 ]
