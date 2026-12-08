<?php
/**
 * Standalone PSR-4 autoloader for Medel Analytics SDK.
 * Allows drop-in usage in non-Composer PHP projects via `require 'autoload.php';`.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'Medel\\Analytics\\';
    $baseDir = __DIR__ . '/src/';
    $len = strlen($prefix);

    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }

    $relativeClass = substr($class, $len);
    $file = $baseDir . str_replace('\\', DIRECTORY_SEPARATOR, $relativeClass) . '.php';

    if (is_file($file)) {
        require $file;
    }
});
