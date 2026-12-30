<?php

/**
 * HTML entities: htmlspecialchars_decode, htmlentities, html_entity_decode and
 * strip_tags. Byte-oriented, no FFI, like the rest of the string stdlib.
 *
 * The named-entity table is the HTML 4.01 set php uses by default
 * (get_html_translation_table(HTML_ENTITIES, ENT_QUOTES|ENT_HTML401, "UTF-8")),
 * generated from php itself so the mapping is exact by construction rather than
 * transcribed. 252 named entities plus the numeric forms; the HTML5-only names
 * are deliberately out (php only decodes those under ENT_HTML5).
 *
 * Flags follow php: bit 1 = double quotes, bit 2 = single quotes
 * (ENT_COMPAT = 2, ENT_QUOTES = 3, ENT_NOQUOTES = 0).
 */

/** @return array<string,string> UTF-8 char => entity NAME (no & or ;) */
function __mc_html_entities_enc(): array
{
    return [
        "\x22" => "quot",
        "\x26" => "amp",
        "\x3C" => "lt",
        "\x3E" => "gt",
        "\xC2\xA0" => "nbsp",
        "\xC2\xA1" => "iexcl",
        "\xC2\xA2" => "cent",
        "\xC2\xA3" => "pound",
        "\xC2\xA4" => "curren",
        "\xC2\xA5" => "yen",
        "\xC2\xA6" => "brvbar",
        "\xC2\xA7" => "sect",
        "\xC2\xA8" => "uml",
        "\xC2\xA9" => "copy",
        "\xC2\xAA" => "ordf",
        "\xC2\xAB" => "laquo",
        "\xC2\xAC" => "not",
        "\xC2\xAD" => "shy",
        "\xC2\xAE" => "reg",
        "\xC2\xAF" => "macr",
        "\xC2\xB0" => "deg",
        "\xC2\xB1" => "plusmn",
        "\xC2\xB2" => "sup2",
        "\xC2\xB3" => "sup3",
        "\xC2\xB4" => "acute",
        "\xC2\xB5" => "micro",
        "\xC2\xB6" => "para",
        "\xC2\xB7" => "middot",
        "\xC2\xB8" => "cedil",
        "\xC2\xB9" => "sup1",
        "\xC2\xBA" => "ordm",
        "\xC2\xBB" => "raquo",
        "\xC2\xBC" => "frac14",
        "\xC2\xBD" => "frac12",
        "\xC2\xBE" => "frac34",
        "\xC2\xBF" => "iquest",
        "\xC3\x80" => "Agrave",
        "\xC3\x81" => "Aacute",
        "\xC3\x82" => "Acirc",
        "\xC3\x83" => "Atilde",
        "\xC3\x84" => "Auml",
        "\xC3\x85" => "Aring",
        "\xC3\x86" => "AElig",
        "\xC3\x87" => "Ccedil",
        "\xC3\x88" => "Egrave",
        "\xC3\x89" => "Eacute",
        "\xC3\x8A" => "Ecirc",
        "\xC3\x8B" => "Euml",
        "\xC3\x8C" => "Igrave",
        "\xC3\x8D" => "Iacute",
        "\xC3\x8E" => "Icirc",
        "\xC3\x8F" => "Iuml",
        "\xC3\x90" => "ETH",
        "\xC3\x91" => "Ntilde",
        "\xC3\x92" => "Ograve",
        "\xC3\x93" => "Oacute",
        "\xC3\x94" => "Ocirc",
        "\xC3\x95" => "Otilde",
        "\xC3\x96" => "Ouml",
        "\xC3\x97" => "times",
        "\xC3\x98" => "Oslash",
        "\xC3\x99" => "Ugrave",
        "\xC3\x9A" => "Uacute",
        "\xC3\x9B" => "Ucirc",
        "\xC3\x9C" => "Uuml",
        "\xC3\x9D" => "Yacute",
        "\xC3\x9E" => "THORN",
        "\xC3\x9F" => "szlig",
        "\xC3\xA0" => "agrave",
        "\xC3\xA1" => "aacute",
        "\xC3\xA2" => "acirc",
        "\xC3\xA3" => "atilde",
        "\xC3\xA4" => "auml",
        "\xC3\xA5" => "aring",
        "\xC3\xA6" => "aelig",
        "\xC3\xA7" => "ccedil",
        "\xC3\xA8" => "egrave",
        "\xC3\xA9" => "eacute",
        "\xC3\xAA" => "ecirc",
        "\xC3\xAB" => "euml",
        "\xC3\xAC" => "igrave",
        "\xC3\xAD" => "iacute",
        "\xC3\xAE" => "icirc",
        "\xC3\xAF" => "iuml",
        "\xC3\xB0" => "eth",
        "\xC3\xB1" => "ntilde",
        "\xC3\xB2" => "ograve",
        "\xC3\xB3" => "oacute",
        "\xC3\xB4" => "ocirc",
        "\xC3\xB5" => "otilde",
        "\xC3\xB6" => "ouml",
        "\xC3\xB7" => "divide",
        "\xC3\xB8" => "oslash",
        "\xC3\xB9" => "ugrave",
        "\xC3\xBA" => "uacute",
        "\xC3\xBB" => "ucirc",
        "\xC3\xBC" => "uuml",
        "\xC3\xBD" => "yacute",
        "\xC3\xBE" => "thorn",
        "\xC3\xBF" => "yuml",
        "\xC5\x92" => "OElig",
        "\xC5\x93" => "oelig",
        "\xC5\xA0" => "Scaron",
        "\xC5\xA1" => "scaron",
        "\xC5\xB8" => "Yuml",
        "\xC6\x92" => "fnof",
        "\xCB\x86" => "circ",
        "\xCB\x9C" => "tilde",
        "\xCE\x91" => "Alpha",
        "\xCE\x92" => "Beta",
        "\xCE\x93" => "Gamma",
        "\xCE\x94" => "Delta",
        "\xCE\x95" => "Epsilon",
        "\xCE\x96" => "Zeta",
        "\xCE\x97" => "Eta",
        "\xCE\x98" => "Theta",
        "\xCE\x99" => "Iota",
        "\xCE\x9A" => "Kappa",
        "\xCE\x9B" => "Lambda",
        "\xCE\x9C" => "Mu",
        "\xCE\x9D" => "Nu",
        "\xCE\x9E" => "Xi",
        "\xCE\x9F" => "Omicron",
        "\xCE\xA0" => "Pi",
        "\xCE\xA1" => "Rho",
        "\xCE\xA3" => "Sigma",
        "\xCE\xA4" => "Tau",
        "\xCE\xA5" => "Upsilon",
        "\xCE\xA6" => "Phi",
        "\xCE\xA7" => "Chi",
        "\xCE\xA8" => "Psi",
        "\xCE\xA9" => "Omega",
        "\xCE\xB1" => "alpha",
        "\xCE\xB2" => "beta",
        "\xCE\xB3" => "gamma",
        "\xCE\xB4" => "delta",
        "\xCE\xB5" => "epsilon",
        "\xCE\xB6" => "zeta",
        "\xCE\xB7" => "eta",
        "\xCE\xB8" => "theta",
        "\xCE\xB9" => "iota",
        "\xCE\xBA" => "kappa",
        "\xCE\xBB" => "lambda",
        "\xCE\xBC" => "mu",
        "\xCE\xBD" => "nu",
        "\xCE\xBE" => "xi",
        "\xCE\xBF" => "omicron",
        "\xCF\x80" => "pi",
        "\xCF\x81" => "rho",
        "\xCF\x82" => "sigmaf",
        "\xCF\x83" => "sigma",
        "\xCF\x84" => "tau",
        "\xCF\x85" => "upsilon",
        "\xCF\x86" => "phi",
        "\xCF\x87" => "chi",
        "\xCF\x88" => "psi",
        "\xCF\x89" => "omega",
        "\xCF\x91" => "thetasym",
        "\xCF\x92" => "upsih",
        "\xCF\x96" => "piv",
        "\xE2\x80\x82" => "ensp",
        "\xE2\x80\x83" => "emsp",
        "\xE2\x80\x89" => "thinsp",
        "\xE2\x80\x8C" => "zwnj",
        "\xE2\x80\x8D" => "zwj",
        "\xE2\x80\x8E" => "lrm",
        "\xE2\x80\x8F" => "rlm",
        "\xE2\x80\x93" => "ndash",
        "\xE2\x80\x94" => "mdash",
        "\xE2\x80\x98" => "lsquo",
        "\xE2\x80\x99" => "rsquo",
        "\xE2\x80\x9A" => "sbquo",
        "\xE2\x80\x9C" => "ldquo",
        "\xE2\x80\x9D" => "rdquo",
        "\xE2\x80\x9E" => "bdquo",
        "\xE2\x80\xA0" => "dagger",
        "\xE2\x80\xA1" => "Dagger",
        "\xE2\x80\xA2" => "bull",
        "\xE2\x80\xA6" => "hellip",
        "\xE2\x80\xB0" => "permil",
        "\xE2\x80\xB2" => "prime",
        "\xE2\x80\xB3" => "Prime",
        "\xE2\x80\xB9" => "lsaquo",
        "\xE2\x80\xBA" => "rsaquo",
        "\xE2\x80\xBE" => "oline",
        "\xE2\x81\x84" => "frasl",
        "\xE2\x82\xAC" => "euro",
        "\xE2\x84\x91" => "image",
        "\xE2\x84\x98" => "weierp",
        "\xE2\x84\x9C" => "real",
        "\xE2\x84\xA2" => "trade",
        "\xE2\x84\xB5" => "alefsym",
        "\xE2\x86\x90" => "larr",
        "\xE2\x86\x91" => "uarr",
        "\xE2\x86\x92" => "rarr",
        "\xE2\x86\x93" => "darr",
        "\xE2\x86\x94" => "harr",
        "\xE2\x86\xB5" => "crarr",
        "\xE2\x87\x90" => "lArr",
        "\xE2\x87\x91" => "uArr",
        "\xE2\x87\x92" => "rArr",
        "\xE2\x87\x93" => "dArr",
        "\xE2\x87\x94" => "hArr",
        "\xE2\x88\x80" => "forall",
        "\xE2\x88\x82" => "part",
        "\xE2\x88\x83" => "exist",
        "\xE2\x88\x85" => "empty",
        "\xE2\x88\x87" => "nabla",
        "\xE2\x88\x88" => "isin",
        "\xE2\x88\x89" => "notin",
        "\xE2\x88\x8B" => "ni",
        "\xE2\x88\x8F" => "prod",
        "\xE2\x88\x91" => "sum",
        "\xE2\x88\x92" => "minus",
        "\xE2\x88\x97" => "lowast",
        "\xE2\x88\x9A" => "radic",
        "\xE2\x88\x9D" => "prop",
        "\xE2\x88\x9E" => "infin",
        "\xE2\x88\xA0" => "ang",
        "\xE2\x88\xA7" => "and",
        "\xE2\x88\xA8" => "or",
        "\xE2\x88\xA9" => "cap",
        "\xE2\x88\xAA" => "cup",
        "\xE2\x88\xAB" => "int",
        "\xE2\x88\xB4" => "there4",
        "\xE2\x88\xBC" => "sim",
        "\xE2\x89\x85" => "cong",
        "\xE2\x89\x88" => "asymp",
        "\xE2\x89\xA0" => "ne",
        "\xE2\x89\xA1" => "equiv",
        "\xE2\x89\xA4" => "le",
        "\xE2\x89\xA5" => "ge",
        "\xE2\x8A\x82" => "sub",
        "\xE2\x8A\x83" => "sup",
        "\xE2\x8A\x84" => "nsub",
        "\xE2\x8A\x86" => "sube",
        "\xE2\x8A\x87" => "supe",
        "\xE2\x8A\x95" => "oplus",
        "\xE2\x8A\x97" => "otimes",
        "\xE2\x8A\xA5" => "perp",
        "\xE2\x8B\x85" => "sdot",
        "\xE2\x8C\x88" => "lceil",
        "\xE2\x8C\x89" => "rceil",
        "\xE2\x8C\x8A" => "lfloor",
        "\xE2\x8C\x8B" => "rfloor",
        "\xE2\x8C\xA9" => "lang",
        "\xE2\x8C\xAA" => "rang",
        "\xE2\x97\x8A" => "loz",
        "\xE2\x99\xA0" => "spades",
        "\xE2\x99\xA3" => "clubs",
        "\xE2\x99\xA5" => "hearts",
        "\xE2\x99\xA6" => "diams",
    ];
}

/** The decode table, built on first use and kept: it is ~250 entries. */
final class __McHtmlTables
{
    /** @var array<string, string> */
    public static array $dec = [];
    /** @var array<string, string> */
    public static array $enc = [];
}

/** @return array<string,string> entity NAME => UTF-8 char */
function __mc_html_entities_dec(): array
{
    return [
        "quot" => "\x22",
        "amp" => "\x26",
        "lt" => "\x3C",
        "gt" => "\x3E",
        "nbsp" => "\xC2\xA0",
        "iexcl" => "\xC2\xA1",
        "cent" => "\xC2\xA2",
        "pound" => "\xC2\xA3",
        "curren" => "\xC2\xA4",
        "yen" => "\xC2\xA5",
        "brvbar" => "\xC2\xA6",
        "sect" => "\xC2\xA7",
        "uml" => "\xC2\xA8",
        "copy" => "\xC2\xA9",
        "ordf" => "\xC2\xAA",
        "laquo" => "\xC2\xAB",
        "not" => "\xC2\xAC",
        "shy" => "\xC2\xAD",
        "reg" => "\xC2\xAE",
        "macr" => "\xC2\xAF",
        "deg" => "\xC2\xB0",
        "plusmn" => "\xC2\xB1",
        "sup2" => "\xC2\xB2",
        "sup3" => "\xC2\xB3",
        "acute" => "\xC2\xB4",
        "micro" => "\xC2\xB5",
        "para" => "\xC2\xB6",
        "middot" => "\xC2\xB7",
        "cedil" => "\xC2\xB8",
        "sup1" => "\xC2\xB9",
        "ordm" => "\xC2\xBA",
        "raquo" => "\xC2\xBB",
        "frac14" => "\xC2\xBC",
        "frac12" => "\xC2\xBD",
        "frac34" => "\xC2\xBE",
        "iquest" => "\xC2\xBF",
        "Agrave" => "\xC3\x80",
        "Aacute" => "\xC3\x81",
        "Acirc" => "\xC3\x82",
        "Atilde" => "\xC3\x83",
        "Auml" => "\xC3\x84",
        "Aring" => "\xC3\x85",
        "AElig" => "\xC3\x86",
        "Ccedil" => "\xC3\x87",
        "Egrave" => "\xC3\x88",
        "Eacute" => "\xC3\x89",
        "Ecirc" => "\xC3\x8A",
        "Euml" => "\xC3\x8B",
        "Igrave" => "\xC3\x8C",
        "Iacute" => "\xC3\x8D",
        "Icirc" => "\xC3\x8E",
        "Iuml" => "\xC3\x8F",
        "ETH" => "\xC3\x90",
        "Ntilde" => "\xC3\x91",
        "Ograve" => "\xC3\x92",
        "Oacute" => "\xC3\x93",
        "Ocirc" => "\xC3\x94",
        "Otilde" => "\xC3\x95",
        "Ouml" => "\xC3\x96",
        "times" => "\xC3\x97",
        "Oslash" => "\xC3\x98",
        "Ugrave" => "\xC3\x99",
        "Uacute" => "\xC3\x9A",
        "Ucirc" => "\xC3\x9B",
        "Uuml" => "\xC3\x9C",
        "Yacute" => "\xC3\x9D",
        "THORN" => "\xC3\x9E",
        "szlig" => "\xC3\x9F",
        "agrave" => "\xC3\xA0",
        "aacute" => "\xC3\xA1",
        "acirc" => "\xC3\xA2",
        "atilde" => "\xC3\xA3",
        "auml" => "\xC3\xA4",
        "aring" => "\xC3\xA5",
        "aelig" => "\xC3\xA6",
        "ccedil" => "\xC3\xA7",
        "egrave" => "\xC3\xA8",
        "eacute" => "\xC3\xA9",
        "ecirc" => "\xC3\xAA",
        "euml" => "\xC3\xAB",
        "igrave" => "\xC3\xAC",
        "iacute" => "\xC3\xAD",
        "icirc" => "\xC3\xAE",
        "iuml" => "\xC3\xAF",
        "eth" => "\xC3\xB0",
        "ntilde" => "\xC3\xB1",
        "ograve" => "\xC3\xB2",
        "oacute" => "\xC3\xB3",
        "ocirc" => "\xC3\xB4",
        "otilde" => "\xC3\xB5",
        "ouml" => "\xC3\xB6",
        "divide" => "\xC3\xB7",
        "oslash" => "\xC3\xB8",
        "ugrave" => "\xC3\xB9",
        "uacute" => "\xC3\xBA",
        "ucirc" => "\xC3\xBB",
        "uuml" => "\xC3\xBC",
        "yacute" => "\xC3\xBD",
        "thorn" => "\xC3\xBE",
        "yuml" => "\xC3\xBF",
        "OElig" => "\xC5\x92",
        "oelig" => "\xC5\x93",
        "Scaron" => "\xC5\xA0",
        "scaron" => "\xC5\xA1",
        "Yuml" => "\xC5\xB8",
        "fnof" => "\xC6\x92",
        "circ" => "\xCB\x86",
        "tilde" => "\xCB\x9C",
        "Alpha" => "\xCE\x91",
        "Beta" => "\xCE\x92",
        "Gamma" => "\xCE\x93",
        "Delta" => "\xCE\x94",
        "Epsilon" => "\xCE\x95",
        "Zeta" => "\xCE\x96",
        "Eta" => "\xCE\x97",
        "Theta" => "\xCE\x98",
        "Iota" => "\xCE\x99",
        "Kappa" => "\xCE\x9A",
        "Lambda" => "\xCE\x9B",
        "Mu" => "\xCE\x9C",
        "Nu" => "\xCE\x9D",
        "Xi" => "\xCE\x9E",
        "Omicron" => "\xCE\x9F",
        "Pi" => "\xCE\xA0",
        "Rho" => "\xCE\xA1",
        "Sigma" => "\xCE\xA3",
        "Tau" => "\xCE\xA4",
        "Upsilon" => "\xCE\xA5",
        "Phi" => "\xCE\xA6",
        "Chi" => "\xCE\xA7",
        "Psi" => "\xCE\xA8",
        "Omega" => "\xCE\xA9",
        "alpha" => "\xCE\xB1",
        "beta" => "\xCE\xB2",
        "gamma" => "\xCE\xB3",
        "delta" => "\xCE\xB4",
        "epsilon" => "\xCE\xB5",
        "zeta" => "\xCE\xB6",
        "eta" => "\xCE\xB7",
        "theta" => "\xCE\xB8",
        "iota" => "\xCE\xB9",
        "kappa" => "\xCE\xBA",
        "lambda" => "\xCE\xBB",
        "mu" => "\xCE\xBC",
        "nu" => "\xCE\xBD",
        "xi" => "\xCE\xBE",
        "omicron" => "\xCE\xBF",
        "pi" => "\xCF\x80",
        "rho" => "\xCF\x81",
        "sigmaf" => "\xCF\x82",
        "sigma" => "\xCF\x83",
        "tau" => "\xCF\x84",
        "upsilon" => "\xCF\x85",
        "phi" => "\xCF\x86",
        "chi" => "\xCF\x87",
        "psi" => "\xCF\x88",
        "omega" => "\xCF\x89",
        "thetasym" => "\xCF\x91",
        "upsih" => "\xCF\x92",
        "piv" => "\xCF\x96",
        "ensp" => "\xE2\x80\x82",
        "emsp" => "\xE2\x80\x83",
        "thinsp" => "\xE2\x80\x89",
        "zwnj" => "\xE2\x80\x8C",
        "zwj" => "\xE2\x80\x8D",
        "lrm" => "\xE2\x80\x8E",
        "rlm" => "\xE2\x80\x8F",
        "ndash" => "\xE2\x80\x93",
        "mdash" => "\xE2\x80\x94",
        "lsquo" => "\xE2\x80\x98",
        "rsquo" => "\xE2\x80\x99",
        "sbquo" => "\xE2\x80\x9A",
        "ldquo" => "\xE2\x80\x9C",
        "rdquo" => "\xE2\x80\x9D",
        "bdquo" => "\xE2\x80\x9E",
        "dagger" => "\xE2\x80\xA0",
        "Dagger" => "\xE2\x80\xA1",
        "bull" => "\xE2\x80\xA2",
        "hellip" => "\xE2\x80\xA6",
        "permil" => "\xE2\x80\xB0",
        "prime" => "\xE2\x80\xB2",
        "Prime" => "\xE2\x80\xB3",
        "lsaquo" => "\xE2\x80\xB9",
        "rsaquo" => "\xE2\x80\xBA",
        "oline" => "\xE2\x80\xBE",
        "frasl" => "\xE2\x81\x84",
        "euro" => "\xE2\x82\xAC",
        "image" => "\xE2\x84\x91",
        "weierp" => "\xE2\x84\x98",
        "real" => "\xE2\x84\x9C",
        "trade" => "\xE2\x84\xA2",
        "alefsym" => "\xE2\x84\xB5",
        "larr" => "\xE2\x86\x90",
        "uarr" => "\xE2\x86\x91",
        "rarr" => "\xE2\x86\x92",
        "darr" => "\xE2\x86\x93",
        "harr" => "\xE2\x86\x94",
        "crarr" => "\xE2\x86\xB5",
        "lArr" => "\xE2\x87\x90",
        "uArr" => "\xE2\x87\x91",
        "rArr" => "\xE2\x87\x92",
        "dArr" => "\xE2\x87\x93",
        "hArr" => "\xE2\x87\x94",
        "forall" => "\xE2\x88\x80",
        "part" => "\xE2\x88\x82",
        "exist" => "\xE2\x88\x83",
        "empty" => "\xE2\x88\x85",
        "nabla" => "\xE2\x88\x87",
        "isin" => "\xE2\x88\x88",
        "notin" => "\xE2\x88\x89",
        "ni" => "\xE2\x88\x8B",
        "prod" => "\xE2\x88\x8F",
        "sum" => "\xE2\x88\x91",
        "minus" => "\xE2\x88\x92",
        "lowast" => "\xE2\x88\x97",
        "radic" => "\xE2\x88\x9A",
        "prop" => "\xE2\x88\x9D",
        "infin" => "\xE2\x88\x9E",
        "ang" => "\xE2\x88\xA0",
        "and" => "\xE2\x88\xA7",
        "or" => "\xE2\x88\xA8",
        "cap" => "\xE2\x88\xA9",
        "cup" => "\xE2\x88\xAA",
        "int" => "\xE2\x88\xAB",
        "there4" => "\xE2\x88\xB4",
        "sim" => "\xE2\x88\xBC",
        "cong" => "\xE2\x89\x85",
        "asymp" => "\xE2\x89\x88",
        "ne" => "\xE2\x89\xA0",
        "equiv" => "\xE2\x89\xA1",
        "le" => "\xE2\x89\xA4",
        "ge" => "\xE2\x89\xA5",
        "sub" => "\xE2\x8A\x82",
        "sup" => "\xE2\x8A\x83",
        "nsub" => "\xE2\x8A\x84",
        "sube" => "\xE2\x8A\x86",
        "supe" => "\xE2\x8A\x87",
        "oplus" => "\xE2\x8A\x95",
        "otimes" => "\xE2\x8A\x97",
        "perp" => "\xE2\x8A\xA5",
        "sdot" => "\xE2\x8B\x85",
        "lceil" => "\xE2\x8C\x88",
        "rceil" => "\xE2\x8C\x89",
        "lfloor" => "\xE2\x8C\x8A",
        "rfloor" => "\xE2\x8C\x8B",
        "lang" => "\xE2\x8C\xA9",
        "rang" => "\xE2\x8C\xAA",
        "loz" => "\xE2\x97\x8A",
        "spades" => "\xE2\x99\xA0",
        "clubs" => "\xE2\x99\xA3",
        "hearts" => "\xE2\x99\xA5",
        "diams" => "\xE2\x99\xA6",
    ];
}

/** The 5 chars htmlspecialchars covers, honouring the quote flags. */
function __mc_hs_entity(string $ch, int $flags): string
{
    if ($ch === "&") { return "&amp;"; }
    if ($ch === "<") { return "&lt;"; }
    if ($ch === ">") { return "&gt;"; }
    if ($ch === "\"") { return ($flags & 2) !== 0 ? "&quot;" : "\""; }
    if ($ch === "'") { return ($flags & 1) === 0 ? "'" : (($flags & 48) === 16 ? "&apos;" : "&#039;"); }
    return $ch;
}

/**
 * The entity at `$s[$i]` (a `&`) that htmlspecialchars_decode replaces:
 * `length << 8 | byte`, or 0. The length is unbounded (`&#000...38;`), the byte is not.
 */
function __mc_hsd_entity(string $s, int $i, int $flags): int
{
    $n = \strlen($s);
    $k = $i + 1;
    if ($k >= $n) { return 0; }
    $byte = -1;
    $p = \Runtime\Unsafe\addr($s);
    $c = \Runtime\Unsafe\load_u8($p, $k);
    if ($c === 35) {   // &#NN; &#xNN;
        $k = $k + 1;
        $base = 10;
        if ($k < $n && (\Runtime\Unsafe\load_u8($p, $k) | 32) === 120) {
            $base = 16;
            $k = $k + 1;
        }
        $from = $k;
        $v = 0;
        while ($k < $n) {
            $d = \__mc_unhex(\Runtime\Unsafe\load_u8($p, $k));
            if ($d < 0 || $d >= $base) { break; }
            if ($v < 256) { $v = $v * $base + $d; }
            $k = $k + 1;
        }
        if ($k === $from || $k >= $n || \Runtime\Unsafe\load_u8($p, $k) !== 59) { return 0; }
        $byte = $v;
        $k = $k + 1;
    } elseif (($c === 108 || $c === 103) && $k + 2 < $n && \Runtime\Unsafe\load_u8($p, $k + 1) === 116
        && \Runtime\Unsafe\load_u8($p, $k + 2) === 59) {   // lt; gt;
        $byte = $c === 108 ? 60 : 62;
        $k = $k + 3;
    } elseif ($c === 97 && $k + 3 < $n && \Runtime\Unsafe\load_u8($p, $k + 1) === 109
        && \Runtime\Unsafe\load_u8($p, $k + 2) === 112 && \Runtime\Unsafe\load_u8($p, $k + 3) === 59) {   // amp;
        $byte = 38;
        $k = $k + 4;
    } elseif ($c === 113 && \substr_compare($s, 'quot;', $k, 5) === 0) {
        $byte = 34;
        $k = $k + 5;
    } elseif ($c === 97 && ($flags & 48) !== 0 && \substr_compare($s, 'apos;', $k, 5) === 0) {   // not in HTML 4.01
        $byte = 39;
        $k = $k + 5;
    }
    if (($byte === 38 || $byte === 60 || $byte === 62) || ($byte === 34 && ($flags & 2) !== 0)
        || ($byte === 39 && ($flags & 1) !== 0)) {
        return (($k - $i) << 8) | $byte;
    }
    return 0;
}

/**
 * Reverse of htmlspecialchars — ONLY the five special characters, by name or
 * number, never the rest of the named set (that is html_entity_decode's job).
 */
function htmlspecialchars_decode(string $string, int $flags = 3): string
{
    $n = \strlen($string);
    $p = \Runtime\Unsafe\addr($string);
    $drop = 0;
    $i = 0;
    while (($h = \Runtime\Unsafe\find_byte(\Runtime\Unsafe\offset($p, $i), $n - $i, 38)) >= 0) {
        $i = $i + $h;
        $e = \__mc_hsd_entity($string, $i, $flags);
        if ($e === 0) {
            $i = $i + 1;
        } else {
            $drop = $drop + ($e >> 8) - 1;
            $i = $i + ($e >> 8);
        }
    }
    if ($drop === 0) { return $string; }
    $out = \Runtime\Unsafe\str_alloc($n - $drop);
    $o = \Runtime\Unsafe\addr($out);
    $w = 0;
    $from = 0;
    $i = 0;
    while (($h = \Runtime\Unsafe\find_byte(\Runtime\Unsafe\offset($p, $i), $n - $i, 38)) >= 0) {
        $i = $i + $h;
        $e = \__mc_hsd_entity($string, $i, $flags);
        if ($e === 0) {
            $i = $i + 1;
            continue;
        }
        \Runtime\Unsafe\copy(\Runtime\Unsafe\offset($o, $w), \Runtime\Unsafe\offset($p, $from), $i - $from);
        $w = $w + $i - $from;
        \Runtime\Unsafe\store_u8($o, $w, $e & 0xFF);
        $w = $w + 1;
        $i = $i + ($e >> 8);
        $from = $i;
    }
    \Runtime\Unsafe\copy(\Runtime\Unsafe\offset($o, $w), \Runtime\Unsafe\offset($p, $from), $n - $from);
    return $out;
}

/**
 * Encode every character that has an HTML 4.01 named entity. Input is assumed
 * UTF-8 (php's default since 5.4), validated as htmlspecialchars validates it:
 * an invalid sequence is dropped (ENT_IGNORE), becomes U+FFFD (ENT_SUBSTITUTE)
 * or empties the whole result. Under a single-byte encoding php knows, a high
 * byte is named by the character it stands for ({@see __mc_html_sbcs}). Under
 * any other encoding the high bytes pass through and only the ASCII specials are
 * escaped, as they are under ENT_XML1.
 */
function htmlentities(string $string, int $flags = 11, ?string $encoding = null, bool $double_encode = true): string
{
    $tab = __McHtmlTables::$enc;
    if ($tab === []) {
        $tab = __mc_html_entities_enc();
        __McHtmlTables::$enc = $tab;
    }
    // '1' for " & ' < > and every byte >= 0x80, 16 per row
    $special = '0000000000000000' . '0000000000000000' . '0010001100000000' . '0000000000001010'
        . '0000000000000000' . '0000000000000000' . '0000000000000000' . '0000000000000000'
        . '1111111111111111' . '1111111111111111' . '1111111111111111' . '1111111111111111'
        . '1111111111111111' . '1111111111111111' . '1111111111111111' . '1111111111111111';
    $t = \Runtime\Unsafe\addr($special);
    $p = \Runtime\Unsafe\addr($string);
    $n = \strlen($string);
    $utf8 = $encoding === null || $encoding === 'UTF-8' || $encoding === ''
        || \strcasecmp($encoding, 'UTF-8') === 0 || \strcasecmp($encoding, 'UTF8') === 0;
    $xml = ($flags & 48) === 16;   // ENT_XML1: XML names only the five specials
    $cps = $utf8 || $xml ? [] : \__mc_html_sbcs((string)$encoding);
    $sbcs = $cps !== [];
    $out = "";
    $from = 0;   // first byte not yet appended
    $i = 0;
    while ($i < $n) {
        $b = \Runtime\Unsafe\load_u8($p, $i);
        if (\Runtime\Unsafe\load_u8($t, $b) === 48) {
            $i = $i + 1;
            continue;
        }
        $len = 1;
        $rep = "";
        if ($b >= 128) {
            if (!$utf8) {
                if ($sbcs) {
                    $ch = $cps[$b - 128] < 0 ? "" : \__mc_utf8_chr($cps[$b - 128]);
                    if (isset($tab[$ch])) {
                        if ($i > $from) { $out .= \substr($string, $from, $i - $from); }
                        $out .= "&" . $tab[$ch] . ";";
                        $from = $i + 1;
                    }
                }
                $i = $i + 1;
                continue;
            }
            $len = \__mc_utf8_seq_len($string, $i, $n, $b);
            if ($len < 0) {
                // Invalid sequence: -$len bytes are consumed, php's own advance.
                if (($flags & 12) === 0) { return ""; }
                if ($i > $from) { $out .= \substr($string, $from, $i - $from); }
                if (($flags & 12) === 8) { $out .= "\xEF\xBF\xBD"; }
                $i = $i - $len;
                $from = $i;
                continue;
            }
            $ch = \substr($string, $i, $len);
            if (!$xml && isset($tab[$ch])) { $rep = "&" . $tab[$ch] . ";"; }
        } else {
            if ($b === 38 && !$double_encode && \__mc_hs_entity_end($string, $i, $n, $flags & 48) > 0) {
                $i = $i + 1;
                continue;
            }
            $rep = \__mc_hs_entity(\chr($b), $flags);
        }
        if ($rep !== "") {
            if ($i > $from) { $out .= \substr($string, $from, $i - $from); }
            $out .= $rep;
            $from = $i + $len;
        }
        $i = $i + $len;
    }
    if ($from === 0) { return $string; }
    if ($from < $n) { $out .= \substr($string, $from); }
    return $out;
}

/**
 * Code point of each byte 0x80..0xFF (-1 = unmapped) in a single-byte charset the
 * html functions know, by any name in php's `charset_map`; [] for another charset.
 * @return int[]
 */
function __mc_html_sbcs(string $encoding): array
{
    $enc = match (\strtolower($encoding)) {
        'iso-8859-1', 'iso8859-1' => 'ISO-8859-1',
        'iso-8859-5', 'iso8859-5' => 'ISO-8859-5',
        'iso-8859-15', 'iso8859-15' => 'ISO-8859-15',
        'cp866', '866', 'ibm866' => 'CP866',
        'cp1251', 'windows-1251', 'win-1251' => 'Windows-1251',
        'cp1252', 'windows-1252', '1252' => 'Windows-1252',
        'koi8-r', 'koi8-ru', 'koi8r' => 'KOI8-R',
        'macroman' => 'MacRoman',
        default => '',
    };
    if ($enc === '') { return []; }
    if ($enc === 'MacRoman') {   // not an mbstring encoding, so not in its tables
        return [
            196, 197, 199, 201, 209, 214, 220, 225, 224, 226, 228, 227, 229, 231, 233, 232,
            234, 235, 237, 236, 238, 239, 241, 243, 242, 244, 246, 245, 250, 249, 251, 252,
            8224, 176, 162, 163, 167, 8226, 182, 223, 174, 169, 8482, 180, 168, 8800, 198, 216,
            8734, 177, 8804, 8805, 165, 181, 8706, 8721, 8719, 960, 8747, 170, 186, 937, 230, 248,
            191, 161, 172, 8730, 402, 8776, 8710, 171, 187, 8230, 160, 192, 195, 213, 338, 339,
            8211, 8212, 8220, 8221, 8216, 8217, 247, 9674, 255, 376, 8260, 8364, 8249, 8250, 64257, 64258,
            8225, 183, 8218, 8222, 8240, 194, 202, 193, 203, 200, 205, 206, 207, 204, 211, 212,
            63743, 210, 218, 219, 217, 305, 710, 732, 175, 728, 729, 730, 184, 733, 731, 711,
        ];
    }
    return \__mc_mb_sb_tables()[$enc];
}

/** The UTF-8 encoding of one code point. */
function __mc_utf8_chr(int $cp): string
{
    if ($cp < 0x80) { return \chr($cp); }
    if ($cp < 0x800) {
        return \chr(0xC0 | ($cp >> 6)) . \chr(0x80 | ($cp & 0x3F));
    }
    if ($cp < 0x10000) {
        return \chr(0xE0 | ($cp >> 12)) . \chr(0x80 | (($cp >> 6) & 0x3F)) . \chr(0x80 | ($cp & 0x3F));
    }
    return \chr(0xF0 | ($cp >> 18)) . \chr(0x80 | (($cp >> 12) & 0x3F))
        . \chr(0x80 | (($cp >> 6) & 0x3F)) . \chr(0x80 | ($cp & 0x3F));
}

/**
 * Decode named and numeric entities. An unknown name is left verbatim, as php
 * does — `&foo;` stays `&foo;`.
 */
function html_entity_decode(string $string, int $flags = 3, string $encoding = "UTF-8"): string
{
    $n = \strlen($string);
    $amp = \strpos($string, "&");
    if ($amp === false) { return $string; }
    $tab = __McHtmlTables::$dec;
    if ($tab === []) {
        $tab = __mc_html_entities_dec();
        __McHtmlTables::$dec = $tab;
    }
    $out = "";
    $i = 0;
    $a = (int)$amp;
    while (true) {
        // the whole run up to the next `&` in one append
        if ($a > $i) { $out .= \substr($string, $i, $a - $i); }
        $i = $a;
        // The three entities that dominate real text, matched on bytes: no name copy, no table probe.
        if ($i + 3 < $n) {
            $c1 = \ord($string[$i + 1]);
            if (($c1 === 108 || $c1 === 103) && \ord($string[$i + 2]) === 116 && \ord($string[$i + 3]) === 59) {
                $out .= $c1 === 108 ? "<" : ">";
                $i = $i + 4;
                $amp = \strpos($string, "&", $i);
                if ($amp === false) { if ($i < $n) { $out .= \substr($string, $i); } return $out; }
                $a = (int)$amp;
                continue;
            }
            if ($c1 === 97 && $i + 4 < $n && \ord($string[$i + 2]) === 109 && \ord($string[$i + 3]) === 112 && \ord($string[$i + 4]) === 59) {
                $out .= "&";
                $i = $i + 5;
                $amp = \strpos($string, "&", $i);
                if ($amp === false) { if ($i < $n) { $out .= \substr($string, $i); } return $out; }
                $a = (int)$amp;
                continue;
            }
        }
        // No `;` ahead: nothing after this point can be an entity.
        $semi = \strpos($string, ";", $i + 1);
        if ($semi === false) {
            $out .= \substr($string, $i);
            return $out;
        }
        $s = (int)$semi;
        $name = $s - $i > 32 || $s === $i + 1 ? "" : \substr($string, $i + 1, $s - $i - 1);
        if ($name === "") {
            $out .= "&";
            $i = $i + 1;
        } elseif ($name[0] === "#") {
            $digits = \substr($name, 1);
            $cp = -1;
            if ($digits !== "" && ($digits[0] === "x" || $digits[0] === "X")) {
                $hex = \substr($digits, 1);
                if ($hex !== "" && \ctype_xdigit($hex)) { $cp = \hexdec($hex); }
            } elseif ($digits !== "" && \ctype_digit($digits)) {
                $cp = (int)$digits;
            }
            if ($cp < 0 || $cp > 0x10FFFF) {
                $out .= "&";
                $i = $i + 1;
            } elseif (($cp === 34 && ($flags & 2) === 0) || ($cp === 39 && ($flags & 1) === 0)) {
                // The quote flags gate the quote characters here too.
                $out .= "&" . $name . ";";
                $i = $s + 1;
            } else {
                $out .= __mc_utf8_chr($cp);
                $i = $s + 1;
            }
        } elseif ($name === "quot" && ($flags & 2) === 0) {
            $out .= "&quot;";
            $i = $s + 1;
        } elseif ($name === "apos" && ($flags & 48) !== 0) {
            // HTML 4.01 has no &apos;; XML 1.0, XHTML and HTML5 do
            $out .= ($flags & 1) === 0 ? "&apos;" : "'";
            $i = $s + 1;
        } else {
            $rep = $tab[$name] ?? "";
            if ($rep !== "") {
                $out .= $rep;
                $i = $s + 1;
            } else {
                $out .= "&";
                $i = $i + 1;
            }
        }
        $amp = \strpos($string, "&", $i);
        if ($amp === false) {
            if ($i < $n) { $out .= \substr($string, $i); }
            return $out;
        }
        $a = (int)$amp;
    }
}

/**
 * Strip HTML/PHP tags. Follows php's scanner: `<` opens a tag, quoted
 * attribute values may contain `>`, and `<!--` … `-->` is a comment. The
 * `$allowed_tags` parameter is accepted in php's string form ("<b><i>").
 */
function strip_tags(string $string, string $allowed_tags = ""): string
{
    $allowed = "";
    if ($allowed_tags !== "") { $allowed = \strtolower($allowed_tags); }
    $out = "";
    $n = \strlen($string);
    $i = 0;
    while ($i < $n) {
        $run = \strcspn($string, "<", $i);
        if ($run > 0) {
            $out .= \substr($string, $i, $run);
            $i = $i + $run;
            if ($i >= $n) { break; }
        }
        // A comment runs to `-->`.
        if ($i + 3 < $n && \ord($string[$i + 1]) === 33 && \ord($string[$i + 2]) === 45 && \ord($string[$i + 3]) === 45) {
            $end = \strpos($string, "-->", $i + 4);
            $i = $end === false ? $n : (int)$end + 3;
            continue;
        }
        // Scan to the closing `>`, jumping between quotes and `>`.
        $j = $i + 1;
        while ($j < $n) {
            $j = $j + \strcspn($string, "\"'>", $j);
            if ($j >= $n || \ord($string[$j]) === 62) { break; }
            $q = \strpos($string, $string[$j], $j + 1);
            $j = $q === false ? $n : (int)$q + 1;
        }
        if ($j >= $n) {
            // Unterminated tag: php drops the rest.
            break;
        }
        if ($allowed !== "") {
            $tag = \substr($string, $i + 1, $j - $i - 1);
            if ($tag !== "" && $tag[0] === "/") { $tag = \substr($tag, 1); }
            $sp = \strcspn($tag, " \t\n\r\x0B\x0C/");
            $name = \strtolower(\substr($tag, 0, $sp));
            // str_contains, not strpos: the stdlib strpos reports "not found"
            // with a sentinel, and a sentinel test here is one more place to get
            // the polarity wrong.
            if ($name !== "" && \str_contains($allowed, "<" . $name . ">")) {
                $out .= \substr($string, $i, $j - $i + 1);
            }
        }
        $i = $j + 1;
    }
    return $out;
}


/**
 * get_html_translation_table(). HTML_SPECIALCHARS = 0, HTML_ENTITIES = 1 (the
 * constants are not defined by the stdlib). Supported: ENT_HTML401 / ENT_XHTML /
 * ENT_XML1 over UTF-8 or ISO-8859-1. Zend's ENT_HTML5 table (1500+ names) and the
 * other single-byte charsets throw ValueError instead of answering wrongly.
 * @return array<string,string>
 */
function get_html_translation_table(int $table = 0, int $flags = 11, string $encoding = "UTF-8"): array
{
    $doctype = $flags & 48;
    if ($doctype === 48 && $table === 1) {
        throw new \ValueError("get_html_translation_table(): ENT_HTML5 entity table is not supported");
    }
    $enc = \strtoupper($encoding);
    $latin1 = $enc === "ISO-8859-1" || $enc === "ISO8859-1";
    if (!$latin1 && $enc !== "UTF-8" && $enc !== "") {
        throw new \ValueError("get_html_translation_table(): charset \"" . $encoding . "\" is not supported");
    }
    /** @var array<string,string> $t */
    $t = [];
    if (($flags & 2) !== 0) { $t["\""] = "&quot;"; }
    $t["&"] = "&amp;";
    if (($flags & 1) !== 0) { $t["'"] = ($doctype === 16 || $doctype === 48 || ($doctype === 32 && $table === 0)) ? "&apos;" : "&#039;"; }
    $t["<"] = "&lt;";
    $t[">"] = "&gt;";
    if ($table === 1 && $doctype !== 16) {
        foreach (\__mc_html_entities_enc() as $ch => $name) {
            if (\strlen($ch) === 1) { continue; }
            if ($latin1) {
                if (\strlen($ch) !== 2 || \ord($ch[0]) !== 0xC2 && \ord($ch[0]) !== 0xC3) { continue; }
                $t[\chr(((\ord($ch[0]) & 3) << 6) | (\ord($ch[1]) & 63))] = "&" . $name . ";";
            } else {
                $t[$ch] = "&" . $name . ";";
            }
        }
    }
    return $t;
}
