<?php
enum Suit { case H; case S; }
enum Other { case X; }
function check(array $values): string
{
    foreach ($values as $value) {
        if (null === $value || \is_scalar($value)) {
            continue;
        }
        if ($value::class !== ($enumClass ??= $value::class)) {
            return 'mixed ' . $enumClass . ' ' . $value::class;
        }
    }
    return 'one ' . ($enumClass ?? 'none');
}
echo check([Suit::H, Suit::S]), "\n";
echo check([1, 'a', null]), "\n";
echo check([Suit::H, Other::X]), "\n";
