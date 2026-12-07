<?php

declare(strict_types=1);

namespace Tests\Support\ArchFixtures;

/**
 * A class that does what the architecture rules ban, so each rule's control has a known violation to see.
 * Nothing calls it: arch() reads the source and never runs it.
 */
class UsesDebugging
{
    public function run(mixed $value): never
    {
        var_dump($value);
        print_r($value);
        dd($value);
        dump($value);
        eval('return 1;');
        exit('stop');
    }
}
