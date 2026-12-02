<?php
function f(array $rows): void {
  foreach ($rows as [$key, $sid]) {
    $argumentType = $argumentName = $message = null;
    if (str_contains($key, ' ')) {
      [$argumentType, $argumentName] = explode(' ', $key, 2);
    } elseif ('$' === $key[0]) {
      $argumentName = $key;
    } else {
      $argumentType = $key;
    }
    if ($argumentType) { $message .= sprintf('of type "%s" ', $argumentType); }
    if ($argumentName) { $message .= sprintf('named "%s" ', $argumentName); }
    echo $sid, ': ', var_export($message, true), "\n";
  }
}
f([['int $x', 1], ['$y', 2], ['z', 3]]);
