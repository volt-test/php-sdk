<?php

namespace Tests\Support;

final class PhpHandlers
{
    /**
     * The error handler and the exception handler PHP has now; null means none. PHP's own functions
     * for this need PHP 8.5.
     *
     * @return array{callable|null, callable|null}
     */
    public static function current(): array
    {
        $handlers = [set_error_handler(null), set_exception_handler(null)];
        restore_error_handler();
        restore_exception_handler();

        return $handlers;
    }
}
