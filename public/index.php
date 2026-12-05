<?php
/**
 * ep-3 Bookingsystem Entry Point
 */

ob_start();

chdir(dirname(__DIR__));

/**
 * Quickly check the current PHP version.
 */
if (version_compare(PHP_VERSION, '8.1.0') < 0) {
    exit('PHP 8.1+ is required (currently running PHP ' . PHP_VERSION . ')');
}

/**
 * Quickly check if the intl extension is installed.
 */
if (! extension_loaded('intl')) {
	exit('The PHP <a href="http://php.net/manual/de/book.intl.php">intl extension</a> is required but not installed. '
	   . 'Please contact your web hosting provider to get this one fixed.');
}

/**
 * We are using composer (getcomposer.org) to install and autoload the dependencies.
 * Composer will create the entire vendor directory for us, including the autoloader.
 */
$autoloader = 'vendor/autoload.php';

if (! is_readable($autoloader)) {

    $charon = 'module/Base/Charon.php';

    if (! is_readable($charon)) {
        exit('Base module not found');
    }

    /**
     * Display an informative error page.
     */
    require $charon;

    Base\Charon::carry('application', 'installation', 1);
}

/**
 * Load and prepare the autoloader.
 */
require $autoloader;

/**
 * Initialize our PHP environment.
 */
$init = 'config/init.php';

if (! is_readable($init)) {
    exit('Please rename <b>config/init.php.dist</b> to <b>config/init.php</b> and edit its options according to your needs');
}

require $init;

/**
 * Initialize our application with the provided configuration file and ruuuuun!
 */
$application = Zend\Mvc\Application::init(require 'config/application.php');
$application->run();

// Check after dispatch so settings saved by this request are already effective.
// On PHP-FPM the response can be completed before the invoice job starts.
if (PHP_SAPI !== 'cli' && $application->getResponse()->getStatusCode() < 400) {
    try {
        (new \Booking\Service\MonthlyBillingRunner($application->getServiceManager()))->runIfDue(static function () {
            ignore_user_abort(true);
            ini_set('display_errors', '0');
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        });
    } catch (\Throwable $error) {
        error_log('Automatischer Rechnungslauf: ' . $error->getMessage());
    }
}
