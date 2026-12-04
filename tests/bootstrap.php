<?php

$autoload = getenv('KELOOLA_QUOTA_TEST_AUTOLOAD') ?: dirname(__DIR__).'/vendor/autoload.php';
if (! is_file($autoload)) {
    throw new RuntimeException('Install package dev dependencies or set KELOOLA_QUOTA_TEST_AUTOLOAD to an existing compatible Composer autoloader.');
}
$loader = require $autoload;
$loader->addPsr4('Keloola\\Quota\\', dirname(__DIR__).'/src/');
$loader->addPsr4('Keloola\\Quota\\Tests\\', __DIR__.'/');
