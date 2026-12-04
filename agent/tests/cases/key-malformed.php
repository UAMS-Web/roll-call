<?php

/**
 * A key whose install ID is not lowercase letters and digits. run.php covers the other ways
 * parse_install_id() refuses a key.
 */
require __DIR__.'/../wp.php';
require __DIR__.'/../../includes/class-settings.php';
define('ROLLCALL_HUB_URL', 'https://hub.example.org');
define('ROLLCALL_INSTALL_KEY', 'Not_An_Id.not-a-real-secret');

check('malformed key', ['ROLLCALL_INSTALL_KEY is not in the form <install-id>.<secret>.', ''], [Rollcall_Settings::config_problem(), Rollcall_Settings::install_id()]);

finish();
