<?php
// socket_addrinfo_lookup() reports getaddrinfo's code through $error_code; the EAI_* set
$code = 'untouched';
var_dump(socket_addrinfo_lookup('127.0.0.1', '80', ['ai_family' => AF_INET], $code) !== false, $code);
$r = socket_addrinfo_lookup('no.such.host.invalid', null, [], $code);
var_dump($r, $code === EAI_NONAME || $code === EAI_AGAIN || $code === EAI_FAIL || $code === EAI_NODATA);
foreach (['EAI_BADFLAGS', 'EAI_NONAME', 'EAI_AGAIN', 'EAI_FAIL', 'EAI_NODATA', 'EAI_FAMILY', 'EAI_SOCKTYPE', 'EAI_SERVICE', 'EAI_ADDRFAMILY', 'EAI_SYSTEM', 'EAI_OVERFLOW', 'AF_UNSPEC'] as $n) echo $n, ' ', (int)defined($n), "\n";
var_dump(EAI_NONAME !== EAI_AGAIN, AF_UNSPEC);
var_dump(defined('TCP_USER_TIMEOUT') === (PHP_OS === 'Linux'), defined('SO_DETACH_REUSEPORT_BPF') === (PHP_OS === 'Linux'));
var_dump(socket_cmsg_space(SOL_SOCKET, SCM_RIGHTS, 2) > 0);
