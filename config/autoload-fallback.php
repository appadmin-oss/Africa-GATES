<?php
/**
 * A second autoloader for our own classes, registered AFTER Composer's.
 *
 * WHAT HAPPENED (6 Dec 2026). The production log read
 *
 *     Class "AfricaGates\LoveExchange\Network" not found in …/ConsoleController.php:64
 *
 * while src/LoveExchange/Network.php was on the server, freshly extracted beside the file
 * calling it. The vendor/ directory there was built elsewhere and uploaded (there is no shell
 * to run composer), with an AUTHORITATIVE class map — or an APCu-cached one, which remembers a
 * miss as well as a hit. Either way the map lists the classes that existed on the day it was
 * built, and Composer then answers "no such class" for every class added since, without ever
 * looking at src/. Deploys here are zips of src/ without vendor/, so every new class shipped
 * after that day was dead on arrival — and the symptom names the class, which reads as a
 * missing file and sends somebody hunting for one.
 *
 * So this maps AfricaGates\ to src/ exactly as composer.json's psr-4 does, appended to the
 * autoload chain: Composer answers first as always, and only a class it does not know reaches
 * this. It is a plain file required by path, never a class — a fallback that itself needed
 * autoloading would fail in exactly the case it exists for. Must PARSE on PHP 7.4 (see the
 * preconditions in public/index.php).
 */
spl_autoload_register(static function ($class) {
    $prefix = 'AfricaGates\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) return;
    $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) require $file;
});
