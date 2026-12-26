<?php

// openssl_x509_parse: PHP 8.6's `criticalExtensions`, absent when none is critical.
$crit = <<<'PEM'
-----BEGIN CERTIFICATE-----
MIIDBzCCAe+gAwIBAgIUeH/bCEPg13xDehYqL9U28zOaPOEwDQYJKoZIhvcNAQEL
BQAwFzEVMBMGA1UEAwwMY3JpdC5leGFtcGxlMCAXDTI2MTIyNTA3NTYxMloYDzIx
MjYxMjAxMDc1NjEyWjAXMRUwEwYDVQQDDAxjcml0LmV4YW1wbGUwggEiMA0GCSqG
SIb3DQEBAQUAA4IBDwAwggEKAoIBAQCMRfrDLQd1h8RruFvAf3daIF3+SBs4jO4y
g104YiEx7H6jOJ84inPgULJWlYDmPwdNdtJuRjLxelxWde7jekr8GCsBGYMQdvHZ
vH7hdU9gXngVjfyaseiPr+UdAzM/Iy8KeWlaJUo416fUQF8RiDMeayPuFDkegBeZ
NZKd4dY1GrWxMbxWwG3URRaj73F43fp+YJGeNZWPSUix/baDgY/Y/BmjE67NDEM7
1NhE7ZbJdWnrpPZVVB2XcxlJdC99gUl+dIhGyu4YZAKA9wQAvgpi+n3n0czfIgCM
u/QdeUwgt0XMWILwLFozzZlhfg2/hSvcLbYS8pT9Jzvo/BNGzLsDAgMBAAGjSTBH
MAwGA1UdEwEB/wQCMAAwDgYDVR0PAQH/BAQDAgWgMBcGA1UdEQQQMA6CDGNyaXQu
ZXhhbXBsZTAOBgMqAwQBAf8EBAwCaGkwDQYJKoZIhvcNAQELBQADggEBADarch7R
mHX+a0qzsNMHI8sQ3xpasZd4bAcXizjPBGP4ovdXSO6+jBLuu0A03hool/0pctyv
L4Fe46N1SQvChf2NgbBWbSUPvAMWJFwUG9s5B5vr2YGqO/VFIazblgr5PeSHllNF
oJA8u/c0FMM0eU2007vfy8h6fCxQXwZpyqWgYiNigclFAZcLsbLun3qRyVyrt0LI
mrYBVETA2KyQLX0sC3pITIwn5CCrr3g5n816EQkDduS7MZHnZM2w4/SwM8OlFVBr
QKGj0ZRuJzIGHFotcneR72sU2WJ/ny4tdaRSqfhei2Ken1tcL6XG2jD0tym/p+jb
5bJVtbFLsZd74+c=
-----END CERTIFICATE-----
PEM;

$a = openssl_x509_parse($crit);
var_dump($a['criticalExtensions']);
var_dump(array_keys($a['extensions']));
print_r(array_keys($a));
$a = openssl_x509_parse($crit, false);
var_dump($a['criticalExtensions']);
$plain = openssl_x509_parse(file_get_contents(__DIR__ . '/../fixtures/tls_localhost.pem'));
var_dump(isset($plain['criticalExtensions']), $plain['criticalExtensions'] ?? null);
