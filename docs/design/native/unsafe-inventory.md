# Inventory: the LLVM `bi*` emitters (#821)

Generated 2026-11-25 from `src/Compile/Mir/Passes/EmitLlvmBuiltins.php` (one row per `bi*` method, 178 with the new
`biUnsafeStrAlloc`; the "191" of the issue counted dispatch lines). Migration rule: [unsafe-stdlib.md](unsafe-stdlib.md) §9.

Columns:
- **PHP body**: a global function of that name in `src/Runtime` (stdlib), `prelude/*.php` (prelude) or
  `prelude/native/*.php` (native-prelude); `-` = none (the emitter is the only implementation; native lowers it or
  routes it to a helper of another name).
- **native today**: `lowered` = native's own lowering names it (`Lower::BUILTIN_SET`, `LowerBuiltins`, `Routes`),
  `body` = native compiles the PHP body.
- **bench**: called by name from `bench/cases/*.php`. Bench cases that reach an emitter under another name:
  `crc32` → `__mc_crc32b`, `in_array` → `__mc_search` / native `__nat_in_array`, `sort` / `ksort` → `__mc_sort_native` /
  `__mc_sort_assoc`, `json_*` → `__mc_json_ser` / `__mc_json_encode_native` / `__mc_json_escape`, `htmlspecialchars`,
  `sprintf` → `__mc_format`: these are round 2's P1 list.
- **status**: `primitive` = a raw-memory / runtime-plumbing builtin the unsafe surface itself stands on, stays on
  both backends; `round 1 pilot`; `P1` (bench) / `P2` (a PHP body exists: measure it on native, port it onto the
  surface) / `P3` (no PHP body yet).

Round 3 (`stdlib.md` §41): json escape (two-pass exact size), encoder (one by-ref buffer) and decoder byte reads on the
surface; `__mc_sort_native`'s body sorts all-int lists natively on the surface; strspn / strcspn one span scan; trim
one-byte masks; native dynamic-dispatch lookups memoized; native array walk unrolled by four. No emitter deleted: the LLVM
emitters of json / sort / sprintf / strcspn still beat the bodies over the `.o` boundary.

Round 2 (`stdlib.md` §40): surface typed as `Ffi\Ptr`, native strtoupper / strtolower on the body (helpers deleted), crc32 body
slicing-by-8 on the surface, `wrapping_*` lowered natively.

Round 1 pilots, result (`stdlib.md` §38): `strpos`, `substr_count`, `__mir_str_replace_one` and `explode`
(`__nat_explode`) bodies rewritten on the surface, `str_replace__s3` added; native str_replace at parity, explode
1.56× (the array allocator, not the body); no emitter deleted (the LLVM build on the PHP bodies is slower: §38).

| emitter | names | PHP body | native today | bench | status |
|---|---|---|---|---|---|
| biEnumName | __mir_enum_name | - | lowered |  | primitive: keep on both backends |
| biPropInited | __mir_prop_inited | - | lowered |  | primitive: keep on both backends |
| biInitMap | __mir_init_map_ptr, __mir_init_map_words | - | lowered |  | primitive: keep on both backends |
| biObjectClassId | __mir_object_class_id | - | lowered |  | primitive: keep on both backends |
| biDebugBacktrace | debug_backtrace | native-prelude | body |  | P2 (body exists: measure, port to Unsafe) |
| biTaggedCall | manticore_box_int, manticore_unbox_int, manticore_tag | - | - |  | primitive: keep on both backends |
| biNameKeys | __mir_name_keys | - | - |  | primitive: keep on both backends |
| biObjBag | __mir_obj_bag | - | lowered |  | primitive: keep on both backends |
| biUntagStr | __mir_untag_str | native-prelude | body |  | P2 (body exists: measure, port to Unsafe) |
| biStrFromBuffer | str_from_buffer | - | lowered |  | primitive: keep on both backends |
| biUnsafeStrAlloc | __unsafe_str_alloc | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biStrBytes | str_bytes, manticore_str_bytes | - | lowered, - |  | primitive: keep on both backends |
| biRawStrBytes | manticore_raw_str_bytes | - | lowered |  | primitive: keep on both backends |
| biPtrToInt | ptr_to_int | - | lowered |  | primitive: keep on both backends |
| biFnToPtr | fn_to_ptr | - | lowered |  | primitive: keep on both backends |
| biIntToPtr | int_to_ptr | - | lowered |  | primitive: keep on both backends |
| biPtrOffset | ptr_offset | - | lowered |  | primitive: keep on both backends |
| biPeek | peek_i64, peek_i32, peek_i16, peek_i8, peek_u32, peek_u16, peek_u8 | - | lowered |  | primitive: keep on both backends |
| biPoke | poke_i64, poke_i32, poke_i16, poke_i8 | - | lowered |  | primitive: keep on both backends |
| biPeekF64 | peek_f64 | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biPokeF64 | poke_f64 | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biCstrToStr | cstr_to_str | - | lowered |  | primitive: keep on both backends |
| biStdStream | __mir_stdin, __mir_stdout, __mir_stderr | - | lowered |  | primitive: keep on both backends |
| biErrno | __mc_errno | - | lowered |  | primitive: keep on both backends |
| biToCell | __mir_to_cell | - | lowered |  | primitive: keep on both backends |
| biFuncArgsTake | __mir_fa_take | - | lowered |  | primitive: keep on both backends |
| biFnExists | __mir_fn_exists | - | lowered |  | primitive: keep on both backends |
| biRequireValue | __mc_require_value | - | - |  | primitive: keep on both backends |
| biFuncArgsTakeExtra | __mir_fa_takex | - | lowered |  | primitive: keep on both backends |
| biCliArgc | __mir_argc | - | lowered |  | primitive: keep on both backends |
| biCliArgvAt | __mir_argv_at | - | lowered |  | primitive: keep on both backends |
| biStrByteAt | __str_byte_at | - | lowered |  | primitive: keep on both backends |
| biEnvCount | __mir_env_count | - | lowered |  | primitive: keep on both backends |
| biEnvAt | __mir_env_at | - | lowered |  | primitive: keep on both backends |
| biClockNs | __mir_clock_ns | - | lowered |  | primitive: keep on both backends |
| biPoolStart | __mc_pool_start | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biMbAsciiRun | __mc_mb_ascii_run | stdlib | body |  | P2 (body exists: measure, port to Unsafe) |
| biStrCmpBytes | __mc_str_cmp_bytes | stdlib | body |  | P2 (body exists: measure, port to Unsafe) |
| biStrlen | strlen | stdlib | lowered | yes | round 1 pilot |
| biCount | count, sizeof | - | lowered | yes | P1 (bench) |
| biArrayKeyExists |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biCountableModeCall |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biArrayReindex | __mc_array_reindex | stdlib | body |  | P2 (body exists: measure, port to Unsafe) |
| biNbuf |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biWeakArm | __mc_weak_arm | stdlib | body |  | P2 (body exists: measure, port to Unsafe) |
| biObjFromAddr | __mc_obj_from_addr | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biArrayIsList | array_is_list | stdlib | body |  | P2 (body exists: measure, port to Unsafe) |
| biListRangeInto | __mc_list_range_into | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biRangeInt | range | stdlib | body |  | P2 (body exists: measure, port to Unsafe) |
| biSortNative | __mc_sort_native, __mc_sort_assoc | stdlib | body |  | round 3: `__mc_sort_native` body = raw-word merge sort on Unsafe for all-int lists (native sort 4.6× → 1.6×); `__mc_sort_assoc` P1 |
| biIntSeq | __mc_int_seq | stdlib | body |  | P2 (body exists: measure, port to Unsafe) |
| biFastList | __mc_fast_list | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biFastCat | __mc_fast_cat | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biListCatInto | __mc_list_cat_into | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biArrayEndpoint | array_first, array_last, array_key_first, array_key_last | stdlib, - | body, lowered |  | P2 (body exists: measure, port to Unsafe) |
| biArrayCursor | current, pos, key, next, prev, reset, end | stdlib, - | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biArrayKeysSearch |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biArrayKeys |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biArrayValues |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biOrd | ord | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biChr | chr | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biWrapping | Manticore\wrapping_add, _sub, _mul | stdlib | lowered |  | primitive: native lowers it as the plain op since round 2 (was a call into the 32-bit-limb body) |
| biAbs | abs | - | lowered |  | P3 (needs a PHP body) |
| biIntdiv | intdiv | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biPow | pow | - | lowered |  | P3 (needs a PHP body) |
| biPowCell |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biPowIntRuntime |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biFloatUnary | floor, ceil, sqrt, sin, cos, tan, asin, acos, atan, sinh, cosh, tanh, log1p, expm1, asinh, acosh, atanh, exp, log10 | -, stdlib | lowered | yes | P1 (bench) |
| biRound | round | native-prelude | lowered | yes | P1 (bench) |
| biFmod | fmod | - | lowered |  | P3 (needs a PHP body) |
| biFloatBinary | atan2, hypot | - | lowered |  | P3 (needs a PHP body) |
| biLog | log | - | lowered |  | P3 (needs a PHP body) |
| biPi | pi | native-prelude | body |  | P2 (body exists: measure, port to Unsafe) |
| biFloatScale | deg2rad, rad2deg | native-prelude | body |  | P2 (body exists: measure, port to Unsafe) |
| biIntval | intval | - | lowered |  | P3 (needs a PHP body) |
| biFloatval | floatval | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biIsNull |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biIsNumeric | is_numeric | native-prelude | body |  | P2 (body exists: measure, port to Unsafe) |
| biIsType | is_null, is_int, is_integer, is_long, is_string, is_float, is_double, is_bool, is_array, is_object | stdlib | lowered, body | yes | P1 (bench) |
| biGettype | gettype, get_debug_type | native-prelude | body |  | P2 (body exists: measure, port to Unsafe) |
| biMinMax | min, max | - | lowered |  | P3 (needs a PHP body) |
| biDechex | dechex | native-prelude | body |  | P2 (body exists: measure, port to Unsafe) |
| biSubstr | substr | - | lowered |  | round 1 pilot |
| biStrRepeat | str_repeat | stdlib | lowered | yes | P1 (bench) |
| biCaseConv | strtolower, strtoupper | stdlib | body | yes | round 2: native on the PHP body (`__mc_ascii_case`, SWAR), LIR helpers deleted; LLVM emitter stays (body over the `.o` boundary is slower) |
| biStrpos | strpos, stripos | stdlib | body |  | round 1 pilot |
| biStrcspn | strcspn | native-prelude | body |  | round 3: native body = `__mc_span` (256-bit mask set, memchr for one byte), shared with strspn; LLVM emitter stays (#825: its explicit-null length) |
| biStrtrBytes | strtr__bytes | stdlib | body |  | P2 (body exists: measure, port to Unsafe) |
| biCrc32b | __mc_crc32b | stdlib | body |  | round 2: body on Unsafe, slicing-by-8 (bench 1.16×); LLVM emitter stays |
| biCodec |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biFloatBits | __float_bits | - | lowered |  | primitive: keep on both backends |
| biUgt | __ugt | - | - |  | primitive: keep on both backends |
| biRyuMsp | __ryu_msp | - | lowered |  | primitive: keep on both backends |
| biOb | flush | - | lowered |  | P3 (needs a PHP body) |
| biPrint | print | - | lowered |  | P3 (needs a PHP body) |
| biPrintR | print_r | - | lowered |  | P3 (needs a PHP body) |
| biExplode | explode | prelude | lowered | yes | round 1 pilot |
| biInArrayStr |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biInArrayWord |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biSearch |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biImplode | implode, join | - | lowered | yes | round 1 pilot |
| biVarDump | var_dump | - | lowered |  | P3 (needs a PHP body) |
| biFloatRepr | __mir_float_repr | - | lowered |  | primitive: keep on both backends |
| biSprintf | sprintf, printf | - | lowered | yes | P1 (bench) |
| biFmt1 | __mc_fmt_int, __mc_fmt_float, __mc_fmt_str | - | lowered |  | primitive: keep on both backends |
| biFormatRuntime |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biGcCollect | gc_collect_cycles | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biGcSwitch | gc_disable, gc_enable | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biGcEnabled | gc_enabled | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biGcRoots | __mc_gc_roots | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biExit | exit, die | - | lowered | yes | P1 (bench) |
| biErrorLog | error_log | stdlib | body |  | P2 (body exists: measure, port to Unsafe) |
| biMcReflOf | __mc_refl_of | - | - |  | primitive: keep on both backends |
| biMcReflCap | __mc_refl_cap | - | - |  | primitive: keep on both backends |
| biMcReflSlot | __mc_refl_slot | - | - |  | primitive: keep on both backends |
| biMcReflFind | __mc_refl_find | - | lowered |  | primitive: keep on both backends |
| biMcReflFnFind | __mc_refl_fn_find | - | lowered |  | primitive: keep on both backends |
| biMcReflCloFind | __mc_refl_clo_find | - | - |  | primitive: keep on both backends |
| biMcReflCloThis | __mc_refl_clo_this | - | lowered |  | primitive: keep on both backends |
| biMcReflCloCap | __mc_refl_clo_cap | - | - |  | primitive: keep on both backends |
| biMcReflMember | __mc_refl_member | - | lowered |  | primitive: keep on both backends |
| biMcReflFlags | __mc_refl_flags | - | - |  | primitive: keep on both backends |
| biMcReflMrow | __mc_refl_mrow | - | lowered |  | primitive: keep on both backends |
| biMcReflProw | __mc_refl_prow | - | lowered |  | primitive: keep on both backends |
| biMcReflCall1 | __mc_refl_call1 | - | - |  | primitive: keep on both backends |
| biMcReflCall0 | __mc_refl_call0 | - | - |  | primitive: keep on both backends |
| biMcReflPropSet | __mc_refl_prop_set | - | - |  | primitive: keep on both backends |
| biMcReflRowAt | __mc_refl_row_at | - | - |  | primitive: keep on both backends |
| biMcReflTramp | __mc_refl_tramp | - | lowered |  | primitive: keep on both backends |
| biMcReflCtor | __mc_refl_ctor | - | - |  | primitive: keep on both backends |
| biMcReflInvoke | __mc_refl_invoke | - | - |  | primitive: keep on both backends |
| biMcReflParent | __mc_refl_parent | - | lowered |  | primitive: keep on both backends |
| biMcReflName | __mc_refl_name | - | - |  | primitive: keep on both backends |
| biObjAddr | __mc_obj_addr | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biArrayId | __mc_array_id | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biSplObjectId | spl_object_id | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biGetClass | get_class | - | lowered |  | P3 (needs a PHP body) |
| biArrayPop | array_pop | - | lowered |  | P3 (needs a PHP body) |
| biArrayShift | array_shift | - | lowered |  | P3 (needs a PHP body) |
| biArrayUnshift | array_unshift | - | lowered |  | P3 (needs a PHP body) |
| biPutenv | putenv | - | lowered |  | P3 (needs a PHP body) |
| biGetenv | getenv | - | lowered |  | P3 (needs a PHP body) |
| biMemberCallError | __mir_member_call_error | - | - |  | primitive: keep on both backends |
| biThrowError | __mir_throw_error, __mir_throw_type_error, __mir_throw_argcount_error | - | lowered |  | primitive: keep on both backends |
| biConstBool |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biClassAlias | class_alias | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biClassExists | class_exists, enum_exists, interface_exists, trait_exists | - | lowered |  | P3 (needs a PHP body) |
| biExistsDynamic |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biIsCallable | is_callable | stdlib | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biMethodExists | method_exists | - | lowered |  | P3 (needs a PHP body) |
| biMethodExistsErased |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biMethodExistsErasedCell |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biMethodExistsByClassId |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biMethodExistsDynamic |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biPropertyExists | property_exists | - | lowered |  | P3 (needs a PHP body) |
| biPropertyExistsDeclared |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biIsA | is_a, is_subclass_of | - | lowered |  | P3 (needs a PHP body) |
| biIsAStringSubject |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biIsADynamic |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biGetParentClass | get_parent_class | - | lowered |  | P3 (needs a PHP body) |
| biGetParentClassDynamic |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biGetClassMethods | get_class_methods | - | lowered |  | P3 (needs a PHP body) |
| biGetObjectVars | get_object_vars | - | lowered |  | P3 (needs a PHP body) |
| biVarExport | var_export | - | lowered |  | P3 (needs a PHP body) |
| biStrrev | strrev | stdlib | body |  | P2 (body exists: measure, port to Unsafe) |
| biAddslashes | addslashes | native-prelude | body |  | P2 (body exists: measure, port to Unsafe) |
| biJsonEscape | __mc_json_escape | stdlib | body |  | round 3: body two-pass exact size on Unsafe (escape_heavy 4.8× → 1.6×); LLVM emitter stays |
| biJsonEncode | json_encode | stdlib | body | yes | P1 (bench) |
| biJsonEncodeNative | __mc_json_encode_native | stdlib | body |  | round 3: native walker on one by-ref buffer (`__mc_json_put`); 3.3–6.7×: cell traffic of the generic walk, not bytes |
| biSerNative | __mc_ser_native | stdlib | body |  | P2 (body exists: measure, port to Unsafe) |
| biUnserNative | __mc_unser_native | native-prelude | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biUnserOk | __mc_unser_ok | native-prelude | lowered |  | P2 (body exists: measure, port to Unsafe) |
| biJsonDecode |  |  |  |  | round 3: `Runtime\Json\Parser` byte reads on Unsafe (decode 6–7.6× → ~2.4–3×) |
| biJsonValidate |  |  |  |  | P2 (body exists: measure, port to Unsafe) |
| biJsonSer | __mc_json_ser | native-prelude | body |  | P2 (body exists: measure, port to Unsafe) |
| biStrReplaceOne | __mc_str_ireplace_one, __mir_str_replace_one | stdlib | body, lowered |  | round 1 pilot |
| biUrlCodec | __mc_url_encode, __mc_url_decode | stdlib | body |  | P2 (body exists: measure, port to Unsafe) |
| biSubstrCount | substr_count | stdlib | body |  | round 1 pilot |
