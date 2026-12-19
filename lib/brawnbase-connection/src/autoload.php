<?php
/**
 * Manual class loader for the `Brawnbase\Connection` namespace — required
 * once by the version resolver in `connection.php`, never included
 * directly. No Composer autoloader: this library ships inside a WP plugin
 * that must run with zero build step against a bare PHP 7.4+ host.
 *
 * @package Brawnbase_Connect
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Brawnbase\\Connection\\Connection' ) ) {
	require_once __DIR__ . '/Crypto.php';
	require_once __DIR__ . '/Store.php';
	require_once __DIR__ . '/Client.php';
	require_once __DIR__ . '/Connection.php';
}
