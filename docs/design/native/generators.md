# Native backend: generators (M8b, as built)

Branch `spike/native-m8b`, 2026-11-18. Code: `Native\LowerGenerators` (trait of `Lower`), `prelude/native/generators.php`,
small hooks in `Lower` (walk, `lowerFunction`, `ret`, `exprOf`), `LowerObjects` (`foreachIter`, `methodCall`,
`protoCall`, `objCallees`, `classFunctions`), `LowerExceptions` (catch landing, finally chaining) and `StdlibSource`
(demand). Plan row: `gaps.md` §1 "Generators", M8b. Chosen design: a heap frame plus a resume function per generator
(a state machine in LIR), not generators on fibers (one stack each is too costly for code that makes thousands).

## Representation

- **A generator is a native object of class `Generator`** (prelude/native/generators.php: `final class Generator
  implements Iterator`, no PHP-visible properties), pooled like any instance and holding a php handle. Each generator
  function has its own descriptor `nrt_cd_gen_<i>` (Generator's class id, its own size and drop fn `nrt_drop_gen_<i>`),
  as closures do. So `instanceof Generator / Iterator / Traversable`, `get_class`, cells, interface and cell-receiver
  dispatch, `iterator_to_array` and `spl_object_id` need nothing special.
- **Words after the header** (word i at `OBJECT_HEADER_SIZE + 8i`): 0 resume fn, 1 state (0 not started, k suspended
  at yield k, -1 finished), 2 flags (1 running, 2 at the first yield, 4 returned), 3 current (owned cell), 4 key (owned
  cell), 5 largest integer key (php's `largest_used_integer_key`, starts -1), 6 sent (owned cell), 7 return value
  (owned cell), 8 exception to raise at the yield (an owned Throwable, or the destroy marker), then the **frame**: one
  word per value live across a suspend point, the parameters first, then pinned parameters (below).
- The shared plan names a Generator's rc flavor `str` (the LLVM path's frame is a string-headed buffer). Native reads
  it as an object: `Ownership::$genObj` (set only on native's own `Ownership` instance; LLVM output cannot depend on
  it) for lowering-time queries, and the two consumers of plan-baked flavors (`retainFlavor` of a `Box_`, `ownHelper` of
  a memory op) map `str` on a Generator to `obj`.

## Two functions per generator function

- **Creator** (the function's own symbol and calling convention, so direct calls, thunks, closures and methods call it
  unchanged): the ordinary prologue (params, a closure's captures loaded from its env), then a pooled object of this
  function's descriptor, header words initialised, every parameter stored into its frame word with a +1 (the frame
  outlives the call). A parameter the plan owns (`FunctionDef::$ownGenParams`: OwnershipFlow treats a generator's
  params as owned, dropped by the body) needs nothing more; any other counted parameter (a `mixed` one) is also
  stored in a pin word that the drop fn releases.
- **Resume** `<fn>$gen(gen)`: the body, lowered by the ordinary `Lower` (`genPhase` 1): an entry block (the object
  param, the trace entry), the start block (state 0), and per `yield` a suspend and a resume block. `genSuspend` runs
  on the finished LIR, before `prune`:
  1. the entry dispatches on the state word (a compare chain; ponytail: linear in the number of yields);
  2. **liveness over vregs**, with each yield's return given its resume block as successor: the values live into a
     resume block are exactly what crosses that suspend. Each gets a frame word (parameters at fixed words, the creator
     writes them); the yield stores them before its `ret`, the resume block loads them first. Values defined in the
     entry block (the object, the trace slot) are never saved. A frame-slot address (`fslot`) live across a yield is
     refused;
  3. every other `ret` (return, fall-off, an exception's pad, an invalid state) marks the generator finished; every `ret`
     clears the running flag.
  Locals stay in vregs, so the optimizer, the register allocator and the inliner see an ordinary function; nothing is
  spilled that is not live across a yield.

## yield, return, exceptions

- `yield [$k =>] $v`: value and key become owned cells (a borrow is retained), stored as current / key (the previous
  ones dropped); no key takes `++largest`; an explicit integer key above `largest` becomes it (not for the
  `yield from` desugar's re-yield, whose keys are the inner ones). Then the state word, the suspend `ret`. The resume
  block raises the stored exception if any, then the expression's value is the sent cell moved out (+1; null when
  nothing was sent: `Ownership::tempCellOwned` reads a yield as owned).
- `return v`: the value into the return word (an owned local the plan moves goes without a retain), the plan's drops
  and finally bodies, then flags |= returned, current / key dropped (php's are null once finished), `ret`.
- **`throw()`**: the PHP method stores the exception (+1) and resumes; the resume block raises it through the yield's
  pad (`Yield_::$ownLive`, OwnershipFlow's set of locals owned while suspended): catch / finally in the body take it
  like any raise; uncaught, it leaves the resume function (state finished) and the method call, so the consumer sees it.
- **Destruction**: the drop fn of a generator that is not finished (and not running) stores the destroy marker
  `nrt_gen_kill` (a static object of a class id past the exit marker's, count 2^30) as the exception and resumes.
  Every catch landing in a resume body lets the marker pass (`genPass`), every finally runs for it; a throw out of a
  finally while it is pending does not chain under it (`genChainSkip`); a `return` in such a finally ends the
  generator normally. The pads drop the locals the plan owns at that yield, so the frame's values go back; a generator
  never started drops its owned parameters (the start block's check). The drop fn then takes the marker, drops the
  header cells, an unconsumed injected exception and the pins.

## The protocol in PHP

`prelude/native/generators.php` is php's zend_generators.c over six native builtins (`Lower::GEN_NAT`: word read /
write, counted cell read / write, store the exception, run the resume fn by `calli` whose target list is every resume
fn of the program, with a `chkexc`): `__nat_gen_go` (zend_generator_resume: "Cannot resume an already running
generator"), `__nat_gen_init` (ensure_initialized: an unstarted generator runs to its first yield before current /
key / next / valid / send / throw / getReturn / rewind), `rewind` ("Cannot rewind a generator that was already run"),
`send` (the value goes to the yield the generator is suspended at; an unstarted one runs to its first yield first),
`throw` (into a finished generator: thrown in the caller), `getReturn` ("Cannot get return value of a generator that
hasn't returned"). A generator stays at state k while it runs (only the flag says running), so re-entering it
raises, as php does.

## foreach, yield from, stdlib

- **foreach over a Generator**: the front end leaves `iterClass` empty; the walk sets it to `Generator` (value class
  from the generator's element type) and `foreachIter` drives the protocol; the first call is `__nat_fe` (php's
  get_iterator: "Cannot traverse an already closed generator", then rewind). php's loop holds an iterator object, which
  takes an object handle: a bare Generator-class object stands in for it for the loop's duration, so `#N` /
  `spl_object_id` agree with php. A call result the front end spilled into `$__fe_subj_N` is released when the loop
  ends (php frees the subject there: a generator's finally bodies, a destructor), not at the end of the scope. A
  Generator method call typed at the element / return type (`current() : obj<P>`) unboxes the method's cell.
- **yield from** keeps the front end's desugar (`foreach (__mc_yf_gen($src) as $k => $v) { yield $k => $v; }` and
  `getReturn()` as the value). Natively a source known to be a generator becomes `__nat_gen_own($src)` (that generator,
  +1), an array becomes `__nat_yf_arr` (prelude/native); other sources keep `__mc_yf_gen`. The loop's first call is
  `__nat_yf` (no rewind: php goes on from where the inner generator is; "Generator passed to yield from was aborted…",
  "Impossible to yield from the Generator being currently run"). The value is the inner return word, borrowed
  (`__nat_gen_retb`), as the plan reads the desugared block; `$r = yield from …;` is hoisted so the store sees a call.
- `iterator_to_array` / `iterator_count` (prelude/native) and `yield from` over objects go through the Iterator
  protocol on cells: a generator is one more instantiated class there.
- Demand: a `yield` in the program (or a generator in a prelude body) pulls class Generator into the stdlib unit;
  `yield from` pulls `__nat_yf_arr`.

## Fixed on the way (native)

- The reachable walk compiled the methods of every class for a call on a cell or interface receiver; it now takes only
  classes the program instantiates (as the lowering's arms do), adding a class's bodies when the walk finds it
  instantiated later (`lateCallees`). Before, any program loading the SPL prelude reached `FilterIterator::rewind` →
  `SplFileInfo::isLink` → `Fiber::getCurrent` and was refused (yield from, iterator_to_array over a cell).
- `protoCall` (object foreach over an interface, `count()` of a Countable, ArrayAccess) dispatched over every
  implementer, instantiated or not, calling bodies that were never compiled.
- A `return` of a conditional expression in a generator, the `yield from` loop variables (no drops in the plan for a
  loop inside an expression block: the LLVM path leaks them; native synthesises the drops, `genYfDrop`).

## Ceilings (refused unless noted)

- By-reference generators (`function &gen()`), by-reference parameters of a generator, `foreach (gen() as &$v)`:
  references, M6 ("unsupported generator that yields by reference (references, M6)").
- send() / throw() while delegating with `yield from` reach the outer generator's re-yield, not the inner generator
  (the front end's desugar; php forwards them).
- A loop variable reused for generators (or arrays) of different element classes in one function (`local $v`), as for
  arrays.
- `var_dump` / `print_r` of a generator print `Generator` with no properties (php 8.4+ adds `["function"]`); clone is
  not refused (php: Error).
- An exception a finally body throws while its generator is destroyed is dropped (php raises it where the last
  reference went); a yield inside a finally run by destruction suspends instead of php's Error.
- foreach over a closed generator through an `Iterator`-typed (or cell) value raises the rewind message, not "Cannot
  traverse an already closed generator", and takes no iterator handle.
- Front end (shared MIR, both backends; filed): a generator whose every yield is unreachable (`return 5; yield;`,
  `if (false) { yield; }`) is typed by its return value (#764); `$r = yield from [..]` over a literal array stores void. Natively worked around,
  open on LLVM: a foreach subject freed at the end of the scope (#765), the `$r = yield from` loop leak (#766).
