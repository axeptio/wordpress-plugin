<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\Class_\InlineConstructorDefaultToPropertyRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
	->withPaths( array( __DIR__ . '/includes' ) )
	->withPhpSets()
	->withRules( array( InlineConstructorDefaultToPropertyRector::class ) );
