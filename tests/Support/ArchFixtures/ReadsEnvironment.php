<?php

declare(strict_types=1);

namespace Tests\Support\ArchFixtures;

/**
 * A class that reads the environment directly, as the control for the rule keeping env() in config files.
 * Nothing calls it: arch() reads the source and never runs it.
 */
class ReadsEnvironment
{
    public function run(): mixed
    {
        return env('ROLLCALL_AUTH');
    }
}
