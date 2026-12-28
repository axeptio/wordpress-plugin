<?php
/**
 * Constants PHPStan cannot resolve by itself, because WordPress defines them at
 * runtime. Their values are never read: `dynamicConstantNames` keeps the type only.
 *
 * @package Axeptio
 */

defined( 'DB_NAME' ) || define( 'DB_NAME', 'wordpress' );
defined( 'XPWP_URL' ) || define( 'XPWP_URL', 'https://example.org/wp-content/plugins/axeptio-sdk-integration/' );
