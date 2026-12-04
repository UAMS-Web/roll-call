<?php

/**
 * A .test hub: plain http is allowed, and Herd's local certificate authority is trusted when
 * it is there.
 */
require __DIR__.'/../wp.php';
foreach (['class-settings', 'class-collector', 'class-queue', 'class-blocklist', 'class-shipper'] as $file) {
    require __DIR__.'/../../includes/'.$file.'.php';
}
define('ROLLCALL_HUB_URL', 'http://roll-call.test');
define('ROLLCALL_INSTALL_KEY', 'exampleinstall01.not-a-real-secret');

check('a .test host is a development host', [true, ''], [Rollcall_Settings::is_dev_host(), Rollcall_Settings::config_problem()]);

[$home, $ca] = fake_herd_home();

/** The certificate option of one health ping. */
function sent_ca()
{
    WP::$requests = [];
    Rollcall_Shipper::send_health();
    $args = WP::$requests[0]['args'];

    return [isset($args['sslcertificates']) ? $args['sslcertificates'] : null, $args['sslverify']];
}

putenv('HOME='.$home.'/');
check('no certificate file, the default authorities', [null, true], sent_ca());
file_put_contents($ca, 'not a real certificate');
check('the local authority is used, and verification stays on', [$ca, true], sent_ca());
putenv('HOME');
// Where PHP can look the account up (not on Windows), its home is used instead.
$real = '';
if (function_exists('posix_getpwuid')) {
    $real = posix_getpwuid(posix_geteuid())['dir'].'/Library/Application Support/Herd/config/valet/CA/LaravelValetCASelfSigned.pem';
}
check('without HOME, never the certificate from the old HOME', [is_readable($real) ? $real : null, true], sent_ca());

finish();
