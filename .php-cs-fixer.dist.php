<?php

$finder = (new PhpCsFixer\Finder())
    ->in(__DIR__)
    ->exclude(['var', 'prototype'])
    ->notPath([
        'config/bundles.php',
        'config/reference.php',
    ])
;

return (new PhpCsFixer\Config())
    ->setRules([
        '@Symfony' => true,
    ])
    ->setFinder($finder)
    // PHP CS Fixer parses syntax up to PHP 8.5; the app runs on 8.6 and uses no 8.6-only syntax yet.
    ->setUnsupportedPhpVersionAllowed(true)
;
