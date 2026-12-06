<?php
// element writes into superglobals from a function (the sapi layer's requestBegin shape)
function begin(array $server, array $get): void
{
    foreach ($server as $k => $v) {
        $_SERVER[$k] = $v;
    }
    $_GET = [];
    foreach ($get as $k => $v) {
        $_GET[$k] = $v;
    }
    $_POST['n'] = 1;
    $_POST[] = 'tail';
}
begin(['MY_KEY' => 'value', 'OTHER' => 'x'], ['a' => '1', 'b' => '2']);
echo $_SERVER['MY_KEY'], $_SERVER['OTHER'], "\n";
echo json_encode($_GET), json_encode($_POST), "\n";
echo isset($_SERVER['argv']) ? "argv\n" : "no argv\n";
