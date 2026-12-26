<?php

// PHP 8.6 Openssl\Session / Psk / OpensslException.
$pem = <<<'PEM'
-----BEGIN SSL SESSION PARAMETERS-----
MIIEjQIBAQICAwQEAhMCBCAL99wYXZ58k2/JwO7FgVTl188XSA9O3rcMHZhnAA7O
EwQwPJUTMfnaBQNHoToe41Fzhz6Upd7W8D9C427b3KfmstCYDq26My1alKZ6v/5k
hj28oQYCBGsuIaSiBAICHCCjggMpMIIDJTCCAg2gAwIBAgIUCqgFzy+/g4HfJNlh
WSVE0hfEfggwDQYJKoZIhvcNAQELBQAwFDESMBAGA1UEAwwJMTI3LjAuMC4xMB4X
DTI2MDcyNjEyMTgwN1oXDTQ2MDcyMTEyMTgwN1owFDESMBAGA1UEAwwJMTI3LjAu
MC4xMIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA4kSJtC14pXG87gee
Sjcz92EhoxC/IhIjGhoANH3Ez9S8Z9sdI/F6Y/HrM4mJ8LEPockoYOi+2f7Kq2mg
T9QtVTRC/qe/qsJXIlilkcqtQaWb+NPBoUUHcL3xI/+1u3+FxRYbu0lbsUzLiyJo
MIW8B7zq4XT67UAhZOn5hmPqcjgVlebvcZGgCGWXnVrorVQ0XGDFEdk7qZKGZp7F
VT4qw9IHSqx+Lj4VAItn4WAoPqHjwPp9kAi0dMyDgX4tQuHsp9Z4yKOP+OKmk8Fw
u5pk7hJXLHo2P6VtEMvblNDBW2GX358ThjBLOZc8rivmB9BoDsnCd2oPzfjtkNwR
kzYxvwIDAQABo28wbTAdBgNVHQ4EFgQUM/O97U+vqa1cgvzdZXMuYk//vqwwHwYD
VR0jBBgwFoAUM/O97U+vqa1cgvzdZXMuYk//vqwwDwYDVR0TAQH/BAUwAwEB/zAa
BgNVHREEEzARhwR/AAABgglsb2NhbGhvc3QwDQYJKoZIhvcNAQELBQADggEBADIQ
LZP0Gh+ia310ZBFuU6W1EPjkasArID+JGldNqDUg2e70YZVW/3f5URmhCBpRkFWY
Id6XJR/zSngN+pY3L/3Gi9t5ikBfOEGmIo7hGjWGvEOogvdxV9PtMRVZf7Y5Hl0D
y2te2hFSL3rkWinXNna3BpEfo9EvAIjDXBqwi7j9efHy4ByqroZeZGb0bNzIzFk+
8y0KFfApex5JWZy1smapviGlCLmDFGJAgX7PpgZEfVgllyqOwn6KDLiSjFYBjzjg
OP4DYd2BuYaDMxPyyMtY+zsGHxZcPYqmsATJQ8vxu2AATw4mLxgUaxHMih1FFfGu
sVALw/z2w+RE9piOVVKkAgQApQMCARKpBAICHCCqgdMEgdDn3QPsU9LcJN3wKsM0
ecsPbOKnsybeX3ZzZW2DOScaDlYauf/d4GUGnfc/K4y2ELpxb9W85VfBBPx/bXpc
HVnNkudsQB48bI5fo8melVf8B7n4xsRYRen1lMDmH4JPEnCImUsWTAPjni/4oVM5
nbreiArd+ioPo2jvVH9WJCPR+EGLqoMKnLMBj+uADdClVb/6zEW6bryaiHElEkcU
qmCEqRNYUQEFvJNV3xJ1MaiajmXSTYp+gO3EbnHcyvZqE55/cpUcq0EpQmzmFkWL
wYCVrgYCBACfBCSzBAICEew=
-----END SSL SESSION PARAMETERS-----
PEM;

$s = Openssl\Session::import($pem);
var_dump(strlen($s->id), bin2hex($s->id), $s->isResumable(), $s->getTimeout(), $s->getCreatedAt(),
    $s->getProtocol(), $s->getCipher(), $s->hasTicket(), $s->getTicketLifetimeHint());
var_dump($s->export() === $pem . "\n", $s->export(OPENSSL_ENCODING_PEM) === $s->export());
$der = $s->export(OPENSSL_ENCODING_DER);
var_dump(strlen($der), md5($der));
$d = Openssl\Session::import($der, OPENSSL_ENCODING_DER);
var_dump($d->id === $s->id, $d->export() === $s->export());
$ser = serialize($s);
var_dump(md5($ser));
$u = unserialize($ser);
var_dump($u instanceof Openssl\Session, $u->id === $s->id, $u->getCipher(), array_keys($s->__serialize()));

function t(Closure $f): void {
    try { $f(); echo "no error\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
}
t(fn () => Openssl\Session::import('garbage'));
t(fn () => Openssl\Session::import('garbage', OPENSSL_ENCODING_DER));
t(fn () => Openssl\Session::import($pem, 7));
t(fn () => $s->export(7));
t(fn () => new Openssl\Session());
t(fn () => $s->__unserialize(['pem' => $pem]));
t(fn () => unserialize('O:15:"Openssl\Session":0:{}'));
t(fn () => unserialize('O:15:"Openssl\Session":1:{s:3:"pem";s:1:"x";}'));

$p = new Openssl\Psk('secret', 'client1');
var_dump($p->psk, $p->identity, Openssl\Psk::MAX_PSK_LEN, Openssl\Psk::MAX_IDENTITY_LEN);
var_dump((new Openssl\Psk('k'))->identity);
t(fn () => new Openssl\Psk(''));
t(fn () => new Openssl\Psk(str_repeat('a', 257)));
t(fn () => new Openssl\Psk('a', str_repeat('a', 129)));
t(fn () => throw new Openssl\OpensslException('boom', 3));
var_dump(new Openssl\OpensslException() instanceof Exception);
