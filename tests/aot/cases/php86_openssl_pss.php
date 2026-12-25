<?php

// openssl_sign/openssl_verify $padding and PHP 8.6's $salt_length (RSA-PSS).
$key = <<<'PEM'
-----BEGIN PRIVATE KEY-----
MIIEvwIBADANBgkqhkiG9w0BAQEFAASCBKkwggSlAgEAAoIBAQCMRfrDLQd1h8Rr
uFvAf3daIF3+SBs4jO4yg104YiEx7H6jOJ84inPgULJWlYDmPwdNdtJuRjLxelxW
de7jekr8GCsBGYMQdvHZvH7hdU9gXngVjfyaseiPr+UdAzM/Iy8KeWlaJUo416fU
QF8RiDMeayPuFDkegBeZNZKd4dY1GrWxMbxWwG3URRaj73F43fp+YJGeNZWPSUix
/baDgY/Y/BmjE67NDEM71NhE7ZbJdWnrpPZVVB2XcxlJdC99gUl+dIhGyu4YZAKA
9wQAvgpi+n3n0czfIgCMu/QdeUwgt0XMWILwLFozzZlhfg2/hSvcLbYS8pT9Jzvo
/BNGzLsDAgMBAAECggEABHjotVdWsQsampqepkUKH5//jy9qWsO3hnnEu5r5Vvek
0/xmqy1S43h/Lx6GJREmYPRkYiqvzh4qGoGZE7ye7mmw2VCgaqJ4NIp7eyG73aU1
a+6CesYoVYh0pBephx5OjiVv0/VzZ9uMWMqSnWL7ykD9PMZ9Sbkox3Q7T/hW1YuP
30yZ0/SDsfOcc7vjL8WFdTYE6Hp/eE/uYlkUaFhYifDlWNJL+l/RZD4hx+K1DTxF
snNAJjwLiDAU90aubB+5NglOpPNpgK+clWTKkYN2sFvim+eHnRL7ZOnfMubAqmaB
/m+KNbXN/pnO3mYejhFLY2RSwHXyWqJXluSofDerkQKBgQDD5B7l4JZJ63BSdyjb
Sa2aR0U0g6TXpUHgWeVT0QDFBOzqDxTR3ihaQt7vJNjwX9R/agW/zXCNoCvv+5iC
K+nMrJRbWLGw9xpXmisvLJbc2odlyKh0rqD6LQ89SOM+qg3zRzc4J+yMdEoG4Bc2
HuiaQJp+B7s2/MShONRnutSo8wKBgQC3UOfRjdRrxSQbq9iLkS1oRd9/1nUPKpuR
ecq9Tt2NWcuFX/gmLXXbXZsPp6XHj4IMyLA7ENbpEZrxwomwSHJDNHBLhx2ntUZT
m3agDDNnoMKcpmdWCF4sLuFSVSyOk/uqvUzURv3dQhSTRsdUknqyuc+aNOi71wLz
urjt57cpsQKBgQCADi5MpAZbCDgDELZ6s61y/0g0TiKCfhuUZ+/MXQKdyNx/HaDE
mO/UIYbO2k2exWaKbGqZudjsHFrcpKJL5h0OmXraRB7UypRD1BqK2iE8+vYsCYJl
1IqTQMWHkJBNNKmt8U4dvaubHaIO4IsL7CSuQbE81h0CkzaPFjF0JeRDFQKBgQCH
OkaYHjEaAwac5wrKAiFl701tB22472xtR1PYjIoBEMGCtQXgW966IPYW+Uvgx6te
9NiT6dsveU48k45wnTC1BMTl4lls8ttbJ669Z+KvyjZlypcmLuwRWc/bpXtF/kJD
dHttiKUTCAEXl7nJWHjsyQctMWSR1I2X8CElVq6WMQKBgQCU7pxvVJ/dntdEviE4
AXIz0Vii0lH29MwLob61aEaWBME81V9SC1bqG8sdwmMVt7cjCTO8bG6cH4UUVWGh
3SLzwpvORNAr+AyAvehn56Np0FopDp1AYmkSsriILW1u7zoFyWwli3HMRhNZc5ix
SRQCmaDuETGE0vDfS+dNKpw9Vw==
-----END PRIVATE KEY-----
PEM;
$ec = <<<'PEM'
-----BEGIN EC PRIVATE KEY-----
MHcCAQEEICO86aUX+AVa70cqb6OdMdzKXv+fUXVHw7Y85fOBvVeboAoGCCqGSM49
AwEHoUQDQgAEpzUAH+wO44t2QhgGgJMLwpUWJov0ZJfdke+RBsbDbtTArDM8eX2p
Majtvh+D98LXNq9VQ/Dxg0nAZ2DPM3IExQ==
-----END EC PRIVATE KEY-----
PEM;

$pub = openssl_pkey_get_details(openssl_pkey_get_private($key))['key'];
var_dump(OPENSSL_RSA_PSS_SALTLEN_DIGEST, OPENSSL_RSA_PSS_SALTLEN_AUTO, OPENSSL_RSA_PSS_SALTLEN_MAX);
$salts = [OPENSSL_RSA_PSS_SALTLEN_DIGEST, OPENSSL_RSA_PSS_SALTLEN_AUTO, OPENSSL_RSA_PSS_SALTLEN_MAX, 0, 32, 10];
foreach ($salts as $s) {
    var_dump(openssl_sign('data', $sig, $key, 'sha256', OPENSSL_PKCS1_PSS_PADDING, $s));
    echo "sign salt=$s len=", strlen($sig), " verify:";
    foreach ($s === OPENSSL_RSA_PSS_SALTLEN_AUTO ? [OPENSSL_RSA_PSS_SALTLEN_AUTO] : $salts as $v) { echo ' ', openssl_verify('data', $sig, $pub, OPENSSL_ALGO_SHA256, OPENSSL_PKCS1_PSS_PADDING, $v); }
    echo " pkcs1=", openssl_verify('data', $sig, $pub, 'sha256'), "\n";
}
// AUTO signs with OpenSSL's own default (version-dependent), so only an AUTO verify is shown for it above.
// default salt_length
openssl_sign('data', $sig, $key, 'sha256', OPENSSL_PKCS1_PSS_PADDING);
var_dump(openssl_verify('data', $sig, $pub, 'sha256', OPENSSL_PKCS1_PSS_PADDING));
var_dump(openssl_verify('datb', $sig, $pub, 'sha256', OPENSSL_PKCS1_PSS_PADDING));
// salt too long for the key
$out = 'untouched';
var_dump(openssl_sign('data', $out, $key, 'sha256', OPENSSL_PKCS1_PSS_PADDING, 1000));
// PKCS#1 v1.5 spelled out; salt_length is ignored without PSS
openssl_sign('data', $a, $key, 'sha256');
openssl_sign('data', $b, $key, 'sha256', OPENSSL_PKCS1_PADDING, 10);
var_dump($a === $b, openssl_verify(data: 'data', signature: $a, public_key: $pub, algorithm: 'sha256', salt_length: 5));
// an EC key with no padding
var_dump(openssl_sign('data', $e, $ec, 'sha256', 0, 32));
try { openssl_sign('data', $sig, $key, 'sha256', 0, PHP_INT_MAX); } catch (ValueError $x) { echo $x->getMessage(), "\n"; }
try { openssl_verify('data', 'x', $pub, 'sha256', 0, PHP_INT_MIN); } catch (ValueError $x) { echo $x->getMessage(), "\n"; }
