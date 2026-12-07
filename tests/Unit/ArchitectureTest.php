<?php

use Tests\Support\ArchFixtures\ReadsEnvironment;
use Tests\Support\ArchFixtures\UsesDebugging;

/*
| Structural rules for the hub. arch() reads direct references only: a name built in a string or reached
| through dynamic dispatch is not seen, and a green result is not a behavior guarantee. Each rule is paired
| with a control that must see a known violation, so a rule matching nothing cannot pass silently.
|
| A namespace must be one the Composer autoload maps (App, Database\Factories, Database\Seeders): the
| parent `Database` and a list such as ['App', 'Database'] pass with a violation in place.
|
| Out of reach of arch(), so not ruled here:
| - The agent plugin in agent/: its classes are not namespaced or autoloaded, and its files open with the
|   `exit` guard WordPress code uses.
| - WordPress functions in hub code: a function the test process has not defined (add_action, wp_remote_post)
|   is not reported as used, qualified or not, so a rule banning them passes with a violation in place.
*/

foreach (['App', 'Database\Factories', 'Database\Seeders'] as $namespace) {
    arch("{$namespace} leaves no debugging or evaluation behind")
        ->expect($namespace)
        ->not->toUse(['dd', 'dump', 'var_dump', 'print_r', 'eval', 'exit']);

    arch("{$namespace} reads the environment only through config files")
        ->expect($namespace)
        ->not->toUse('env');
}

// Controls for the rules above: each sees a known violation where one is made
arch('the debugging rule sees each of its calls where one is made')
    ->expect(UsesDebugging::class)
    ->toUse(['dd', 'dump', 'var_dump', 'print_r', 'eval', 'exit']);

arch('the environment rule sees a call where one is made')
    ->expect(ReadsEnvironment::class)
    ->toUse('env');
