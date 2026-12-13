<?php

return (new PhpCsFixer\Config())
    ->setRules(['@Symfony' => true])
    ->setFinder((new PhpCsFixer\Finder())->in([__DIR__.'/src', __DIR__.'/later'])->append(glob(__DIR__.'/*.php')))
    ->setCacheFile(__DIR__.'/var/.php-cs-fixer.cache')
    ->setUnsupportedPhpVersionAllowed(true);
