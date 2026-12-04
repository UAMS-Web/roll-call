<?php

/**
 * A hub URL with no host, and constants that are not text.
 */
require __DIR__.'/../wp.php';
require __DIR__.'/../../includes/class-settings.php';
define('ROLLCALL_HUB_URL', 'hub');
define('ROLLCALL_INSTALL_KEY', 'exampleinstall01.not-a-real-secret');

check('no host', 'ROLLCALL_HUB_URL has no host.', Rollcall_Settings::config_problem());

finish();
