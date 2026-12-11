<?php
// an integral float into substr's int parameters (floor() answers a float)

function shorten(string $path, int $limit): string
{
    $limit = floor(($limit - 3) / 2);

    return substr($path, 0, $limit) . '...' . substr($path, -$limit);
}

echo shorten('/var/www/html/some/long/path/file.txt', 15), "\n";
echo shorten('abcdefghij', 9), "\n";
echo substr('hello world', floor(2.0)), "|", substr('hello world', 1.0, 3.0), "\n";
