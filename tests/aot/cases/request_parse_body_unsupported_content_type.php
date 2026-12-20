<?php
// request_parse_body() without a request content type (a CLI run) throws php's RequestParseBodyException
try {
    request_parse_body();
} catch (RequestParseBodyException $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
var_dump(is_subclass_of('RequestParseBodyException', 'Exception'));
