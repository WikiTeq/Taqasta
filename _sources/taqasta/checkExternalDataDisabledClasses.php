<?php
/**
 * Fail the image build when $wgExternalDataDisabledClasses is incomplete.
 *
 * Usage:
 *   php checkExternalDataDisabledClasses.php <ExternalDataDir> <DisabledClassesFile>
 *
 * The script reads PHP with token_get_all(), keeps concrete classes whose
 * extends chain reaches EDConnectorBase or EDParserBase, and checks that
 * each of those classes has a non-empty reason in the Taqasta list or in
 * the extension default DisabledClasses.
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
$includesDir = $extensionDir . '/includes';
$extensionJson = $extensionDir . '/extension.json';

if ( !is_dir( $includesDir ) ) {
	fwrite( STDERR, "ExternalData includes directory not found: $includesDir\n" );
	exit( 1 );
}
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

$classes = [];
$iterator = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $includesDir, FilesystemIterator::SKIP_DOTS )
);
foreach ( $iterator as $file ) {
	if ( !$file->isFile() || !str_ends_with( $file->getFilename(), '.php' ) ) {
		continue;
	}
	$path = $file->getPathname();
	$code = file_get_contents( $path );
	if ( $code === false ) {
		fwrite( STDERR, "Cannot read $path\n" );
		exit( 1 );
	}
	foreach ( wikiTeqExternalDataClassesInCode( $code, $path ) as $name => $info ) {
		if ( isset( $classes[$name] ) ) {
			fwrite( STDERR, "Class $name is declared more than once.\n" );
			exit( 1 );
		}
		$classes[$name] = $info;
	}
}

$concrete = [];
foreach ( $classes as $name => $info ) {
	if ( $info['abstract'] ) {
		continue;
	}
	$reached = wikiTeqExternalDataReachesBase( $name, $classes );
	if ( $reached === null ) {
		fwrite( STDERR, "Cannot resolve the parent chain of $name in {$info['file']}.\n" );
		exit( 1 );
	}
	if ( $reached ) {
		$concrete[] = $name;
	}
}
sort( $concrete );

$config = json_decode( file_get_contents( $extensionJson ), true );
if ( !is_array( $config ) ) {
	fwrite( STDERR, "Cannot parse $extensionJson\n" );
	exit( 1 );
}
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

/**
 * @param string $code
 * @param string $path
 * @return array<string, array{abstract: bool, parent: ?string, file: string}>
 */
function wikiTeqExternalDataClassesInCode( string $code, string $path ): array {
	$tokens = token_get_all( $code );
	$count = count( $tokens );
	$namespace = '';
	$classes = [];

	for ( $i = 0; $i < $count; $i++ ) {
		$token = $tokens[$i];
		if ( !is_array( $token ) ) {
			continue;
		}
		if ( $token[0] === T_NAMESPACE ) {
			$i++;
			$name = wikiTeqExternalDataReadName( $tokens, $i );
			$namespace = $name ?? '';
			continue;
		}
		if ( $token[0] !== T_CLASS ) {
			continue;
		}

		$abstract = false;
		for ( $j = $i - 1; $j >= 0; $j-- ) {
			$prev = $tokens[$j];
			if ( is_array( $prev ) && in_array( $prev[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) {
				continue;
			}
			if ( is_array( $prev ) && in_array( $prev[0], [ T_ABSTRACT, T_FINAL, T_READONLY ], true ) ) {
				if ( $prev[0] === T_ABSTRACT ) {
					$abstract = true;
				}
				continue;
			}
			break;
		}

		$i++;
		wikiTeqExternalDataSkipIgnored( $tokens, $i );
		if ( $i < $count && $tokens[$i] === '(' ) {
			continue;
		}
		if ( $i >= $count || !is_array( $tokens[$i] ) || $tokens[$i][0] !== T_STRING ) {
			// Anonymous class: new class extends ...
			continue;
		}
		$shortName = $tokens[$i][1];
		$fqcn = $namespace === '' ? $shortName : $namespace . '\\' . $shortName;

		$i++;
		wikiTeqExternalDataSkipIgnored( $tokens, $i );
		$parent = null;
		if ( $i < $count && is_array( $tokens[$i] ) && $tokens[$i][0] === T_EXTENDS ) {
			$i++;
			$parent = wikiTeqExternalDataReadName( $tokens, $i );
			if ( $parent === null ) {
				fwrite( STDERR, "Cannot read the parent class of $fqcn in $path.\n" );
				exit( 1 );
			}
			$parent = wikiTeqExternalDataResolveName( $parent, $namespace );
			$i--;
		} else {
			$i--;
		}

		$classes[$fqcn] = [
			'abstract' => $abstract,
			'parent' => $parent,
			'file' => $path,
		];
	}

	return $classes;
}

/**
 * @param array $tokens
 * @param int $i
 */
function wikiTeqExternalDataSkipIgnored( array $tokens, int &$i ): void {
	$count = count( $tokens );
	while ( $i < $count && is_array( $tokens[$i] )
		&& in_array( $tokens[$i][0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true )
	) {
		$i++;
	}
}

/**
 * @param array $tokens
 * @param int $i
 * @return string|null
 */
function wikiTeqExternalDataReadName( array $tokens, int &$i ): ?string {
	wikiTeqExternalDataSkipIgnored( $tokens, $i );
	$count = count( $tokens );
	if ( $i >= $count || !is_array( $tokens[$i] ) ) {
		return null;
	}

	$nameTokens = [ T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR ];
	if ( defined( 'T_NAME_RELATIVE' ) ) {
		$nameTokens[] = T_NAME_RELATIVE;
	}
	if ( !in_array( $tokens[$i][0], $nameTokens, true ) ) {
		return null;
	}

	$name = $tokens[$i][1];
	$i++;
	while ( $i < $count && is_array( $tokens[$i] ) && $tokens[$i][0] === T_NS_SEPARATOR ) {
		$name .= $tokens[$i][1];
		$i++;
		wikiTeqExternalDataSkipIgnored( $tokens, $i );
		if ( $i < $count && is_array( $tokens[$i] ) && $tokens[$i][0] === T_STRING ) {
			$name .= $tokens[$i][1];
			$i++;
			continue;
		}
		break;
	}

	return ltrim( $name, '\\' );
}

/**
 * @param string $name
 * @param string $namespace
 * @return string
 */
function wikiTeqExternalDataResolveName( string $name, string $namespace ): string {
	if ( $namespace === '' || str_contains( $name, '\\' ) ) {
		return $name;
	}
	return $namespace . '\\' . $name;
}

/**
 * @param string $name
 * @param array<string, array{abstract: bool, parent: ?string, file: string}> $classes
 * @return bool|null True if the chain reaches a base class, false if it does not,
 *   null if a parent declared in this extension cannot be resolved.
 */
function wikiTeqExternalDataReachesBase( string $name, array $classes ): ?bool {
	$seen = [];
	while ( $name !== '' ) {
		if ( isset( $seen[$name] ) ) {
			return null;
		}
		$seen[$name] = true;
		if ( $name === 'EDConnectorBase' || $name === 'EDParserBase' ) {
			return true;
		}
		if ( !isset( $classes[$name] ) ) {
			return false;
		}
		$parent = $classes[$name]['parent'];
		if ( $parent === null ) {
			return false;
		}
		if ( !isset( $classes[$parent] ) ) {
			$parentShort = str_contains( $parent, '\\' )
				? substr( $parent, strrpos( $parent, '\\' ) + 1 )
				: $parent;
			if ( str_starts_with( $parentShort, 'EDConnector' ) || str_starts_with( $parentShort, 'EDParser' ) ) {
				return null;
			}
			// Parent is outside this extension, for example Exception or Job.
			return false;
		}
		$name = $parent;
	}
	return false;
}
