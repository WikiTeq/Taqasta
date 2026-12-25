<?php
/**
 * Fail the image build when $wgExternalDataDisabledClasses is incomplete.
 *
 * Usage:
 *   php checkExternalDataDisabledClasses.php <ExternalDataDir> <DisabledClassesFile>
 *
 * The script reads AutoloadClasses from extension.json, loads those classes,
 * and keeps concrete subclasses of EDConnectorBase or EDParserBase via
 * ReflectionClass. Each of those classes must have a non-empty reason in the
 * Taqasta list or in the extension default DisabledClasses.
 *
 * @file
 */

if ( PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' ) {
	echo "This script must be run from the command line\n";
	exit( 1 );
}

if ( $argc !== 3 ) {
	fwrite( STDERR, "Usage: php checkExternalDataDisabledClasses.php <ExternalDataDir> <DisabledClassesFile>\n" );
	exit( 1 );
}

$extensionDir = $argv[1];
$listFile = $argv[2];
$extensionJson = $extensionDir . '/extension.json';

if ( !is_readable( $listFile ) ) {
	fwrite( STDERR, "Disabled classes file not found: $listFile\n" );
	exit( 1 );
}
if ( !is_readable( $extensionJson ) ) {
	fwrite( STDERR, "ExternalData extension.json not found: $extensionJson\n" );
	exit( 1 );
}

$disabled = require $listFile;
if ( !is_array( $disabled ) ) {
	fwrite( STDERR, "$listFile must return an array of class names to reasons.\n" );
	exit( 1 );
}

$config = json_decode( file_get_contents( $extensionJson ), true );
if ( !is_array( $config ) ) {
	fwrite( STDERR, "Cannot parse $extensionJson\n" );
	exit( 1 );
}

$autoloadClasses = $config['AutoloadClasses'] ?? null;
if ( !is_array( $autoloadClasses ) || $autoloadClasses === [] ) {
	fwrite( STDERR, "extension.json is missing AutoloadClasses.\n" );
	exit( 1 );
}

foreach ( $autoloadClasses as $class => $relativePath ) {
	if ( !is_string( $class ) || $class === '' || !is_string( $relativePath ) || $relativePath === '' ) {
		fwrite( STDERR, "AutoloadClasses has an invalid entry.\n" );
		exit( 1 );
	}
	$path = $extensionDir . '/' . $relativePath;
	if ( !is_readable( $path ) ) {
		fwrite( STDERR, "AutoloadClasses file not found for $class: $path\n" );
		exit( 1 );
	}
}

spl_autoload_register( static function ( string $class ) use ( $autoloadClasses, $extensionDir ): void {
	if ( !isset( $autoloadClasses[$class] ) ) {
		return;
	}
	require_once $extensionDir . '/' . $autoloadClasses[$class];
} );

$concrete = [];
foreach ( $autoloadClasses as $class => $relativePath ) {
	if ( !str_starts_with( $class, 'EDConnector' ) && !str_starts_with( $class, 'EDParser' ) ) {
		continue;
	}
	try {
		$reflection = new ReflectionClass( $class );
	} catch ( Throwable $e ) {
		fwrite( STDERR, "Cannot load $class from $relativePath: " . $e->getMessage() . "\n" );
		exit( 1 );
	}
	if ( $reflection->isTrait() || $reflection->isInterface() || $reflection->isAbstract() ) {
		continue;
	}
	if ( $reflection->isSubclassOf( 'EDConnectorBase' ) || $reflection->isSubclassOf( 'EDParserBase' ) ) {
		$concrete[] = $class;
	}
}
sort( $concrete );

foreach ( [ 'Connectors', 'IntegratedConnectors', 'Parsers' ] as $key ) {
	if ( !isset( $config['config'][$key]['value'] ) || !is_array( $config['config'][$key]['value'] ) ) {
		fwrite( STDERR, "extension.json is missing config.$key rules.\n" );
		exit( 1 );
	}
	foreach ( $config['config'][$key]['value'] as $rule ) {
		$class = $rule[1] ?? null;
		if ( !is_string( $class ) || $class === '' ) {
			fwrite( STDERR, "A $key rule does not name a class.\n" );
			exit( 1 );
		}
		if ( !in_array( $class, $concrete, true ) ) {
			fwrite( STDERR, "Config $key names $class, which is not a concrete ExternalData connector or parser.\n" );
			exit( 1 );
		}
	}
}

$extensionDisabled = $config['config']['DisabledClasses']['value'] ?? null;
if ( !is_array( $extensionDisabled ) ) {
	fwrite( STDERR, "extension.json is missing config.DisabledClasses.\n" );
	exit( 1 );
}

$missing = [];
$extra = [];
$badReason = [];
foreach ( $concrete as $class ) {
	if ( array_key_exists( $class, $disabled ) ) {
		$reason = $disabled[$class];
		if ( !is_string( $reason ) || $reason === '' ) {
			$badReason[] = $class;
		}
		continue;
	}
	$reason = $extensionDisabled[$class] ?? null;
	if ( !is_string( $reason ) || $reason === '' ) {
		$missing[] = $class;
	}
}
foreach ( array_keys( $disabled ) as $class ) {
	if ( !in_array( $class, $concrete, true ) ) {
		$extra[] = $class;
	}
}
foreach ( $extensionDisabled as $class => $reason ) {
	if ( !in_array( $class, $concrete, true ) ) {
		$extra[] = $class;
	} elseif ( !array_key_exists( $class, $disabled ) && ( !is_string( $reason ) || $reason === '' ) ) {
		$badReason[] = $class;
	}
}
$extra = array_values( array_unique( $extra ) );
$badReason = array_values( array_unique( $badReason ) );

if ( $missing || $extra || $badReason ) {
	if ( $missing ) {
		fwrite( STDERR, "Missing from ExternalDataDisabledClasses.php and extension.json DisabledClasses:\n  " . implode( "\n  ", $missing ) . "\n" );
	}
	if ( $extra ) {
		fwrite( STDERR, "Not a concrete ExternalData connector or parser:\n  " . implode( "\n  ", $extra ) . "\n" );
	}
	if ( $badReason ) {
		fwrite( STDERR, "Disabled reason must be a non-empty string:\n  " . implode( "\n  ", $badReason ) . "\n" );
	}
	exit( 1 );
}

fwrite( STDOUT, 'ExternalData disabled classes match ' . count( $concrete ) . " concrete connectors and parsers.\n" );
exit( 0 );
