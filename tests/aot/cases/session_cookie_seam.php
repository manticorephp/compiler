<?php

// The session over the request seam: the id travels in the cookie, so a second
// request carrying it reads the first request's data back.
//
// No php oracle — php's CLI has no request to begin — but the Set-Cookie line
// is the same one php's SAPI emits, and it is what a browser has to accept.
$dir = sys_get_temp_dir() . "/mc_sess_seam";
if (!is_dir($dir)) {
    mkdir($dir);
}
ini_set("session.save_path", $dir);

// Request 1: no cookie, so the session is new and its cookie goes out.
\Manticore\Sapi\requestBegin(["REQUEST_URI" => "/"], [], [], []);
session_start();
$_SESSION["hits"] = 1;
$id = session_id();
$hdrs = \Manticore\Sapi\responseHeaders();
echo "headers=", count($hdrs), "\n";
$cookie = "";
foreach ($hdrs as $h) {
    if (str_starts_with($h, "Set-Cookie: ")) {
        $cookie = $h;
    }
}
echo "cookie=", str_replace($id, "<ID>", $cookie), "\n";
echo "idlen=", strlen($id), "\n";
session_write_close();
\Manticore\Sapi\requestEnd();

// Request 2: the browser sends it back, so the same record is read.
\Manticore\Sapi\requestBegin(["REQUEST_URI" => "/"], [], [], ["PHPSESSID" => $id]);
session_start();
echo "same-id=", session_id() === $id ? "yes" : "NO", "\n";
echo "hits=", $_SESSION["hits"], "\n";
$_SESSION["hits"] = 2;
$again = "";
foreach (\Manticore\Sapi\responseHeaders() as $h) {
    if (str_starts_with($h, "Set-Cookie: ")) {
        $again = "resent";
    }
}
echo "cookie-again=", $again === "" ? "no" : $again, "\n";
session_write_close();
\Manticore\Sapi\requestEnd();

// Request 3: still there, and the second request's write is what it reads.
\Manticore\Sapi\requestBegin(["REQUEST_URI" => "/"], [], [], ["PHPSESSID" => $id]);
session_start();
echo "hits=", $_SESSION["hits"], "\n";
session_destroy();
\Manticore\Sapi\requestEnd();

// Strict mode, the default: a cookie with no record behind it is replaced, and
// the replacement is sent. Nothing carries over from the request before.
\Manticore\Sapi\requestBegin(["REQUEST_URI" => "/"], [], [], ["PHPSESSID" => "planted"]);
session_start();
echo "planted-adopted=", session_id() === "planted" ? "YES" : "no", "\n";
$sent = "no";
foreach (\Manticore\Sapi\responseHeaders() as $h) {
    if (str_starts_with($h, "Set-Cookie: PHPSESSID=" . session_id() . ";")) {
        $sent = "yes";
    }
}
echo "new-cookie=", $sent, "\n";
session_destroy();
\Manticore\Sapi\requestEnd();

echo "left=", count(glob($dir . "/*")), "\n";
rmdir($dir);
