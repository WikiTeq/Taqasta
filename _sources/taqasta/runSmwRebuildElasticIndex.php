<?php

$mwHome = getenv( 'MW_HOME' );

if ( !defined( 'MW_CONFIG_FILE' ) && !file_exists( "$mwHome/LocalSettings.php" ) ) {
	define( 'MW_CONFIG_FILE', "$mwHome/DockerSettings.php" );
}

require_once "$mwHome/maintenance/Maintenance.php";

/**
 * Run rebuildElasticIndex.php only after SMW's own checks pass.
 *
 * The script exits 0 when canExecute() fails and when its endpoint is down.
 * Those checks are repeated here. The wait polls quick_ping(), or HTTP
 * ping() when that mode is off. ping() remembers its first answer, so
 * the remembered value is cleared before each try.
 */
class RunSmwRebuildElasticIndex extends Maintenance {

	public function execute() {
		if ( !defined( 'SMW_VERSION' ) ) {
			$this->fatalError( "Semantic MediaWiki is not installed\n" );
		}

		// Same reasons canExecute() uses for a bare exit 0.
		if ( !SMW\Setup::isEnabled() ) {
			$this->fatalError( "You need to have SMW enabled in order to run the maintenance script!\n" );
		}
		if ( !SMW\Setup::isValid( true ) ) {
			$this->fatalError(
				"You need to run `update.php` or `setupStore.php` first before continuing\n" .
				"with this maintenance task!\n"
			);
		}

		try {
			$client = SMW\StoreFactory::getStore()->getConnection( 'elastic' );
		} catch ( Throwable $e ) {
			$this->fatalError( $e->getMessage() . "\n" );
		}
		if ( !method_exists( $client, 'quick_ping' ) ) {
			$this->fatalError( "SMW Elasticsearch client has no quick_ping()\n" );
		}

		if ( !$this->waitForEndpoint( $client ) ) {
			$this->fatalError( "Semantic MediaWiki Elasticsearch endpoint is not reachable\n" );
		}

		$script = getenv( 'MW_HOME' ) . '/extensions/SemanticMediaWiki/maintenance/rebuildElasticIndex.php';
		if ( !is_file( $script ) ) {
			$this->fatalError( "rebuildElasticIndex.php is not installed\n" );
		}

		// showAbort() skips its countdown for the quick option, but that option
		// is not registered. MediaWiki rejects an unknown option before
		// execute(), so the countdown stays.
		if ( !$this->runRebuildScript( $script ) ) {
			$this->fatalError( "Elasticsearch index was not rebuilt, the incomplete task stays\n" );
		}

		// The script removes only the current incomplete task. The legacy flag
		// would otherwise schedule another full rebuild on the next start.
		// Exit 0 is also what a failed ping() produces, so the flag is cleared
		// only after the rebuild section was actually printed.
		$this->clearLegacyRebuildFlag( $client );
	}

	/**
	 * Stream the rebuild script and report whether it rebuilt.
	 *
	 * A dead endpoint makes the script print its message and return, which
	 * MediaWiki turns into exit code 0. The legacy flag must stay in that case.
	 */
	private function runRebuildScript( string $script ): bool {
		$proc = proc_open(
			[ PHP_BINARY, $script ],
			[
				0 => [ 'file', '/dev/null', 'r' ],
				1 => [ 'pipe', 'w' ],
				2 => [ 'pipe', 'w' ],
			],
			$pipes,
			getenv( 'MW_HOME' ) ?: null
		);
		if ( !is_resource( $proc ) ) {
			$this->fatalError( "Could not start rebuildElasticIndex.php\n" );
		}

		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );

		$sawRebuild = false;
		$sawUnavailable = false;
		$carry = '';
		$rc = null;

		while ( $rc === null ) {
			$this->readRebuildPipes( $pipes, $carry, $sawRebuild, $sawUnavailable );
			$status = proc_get_status( $proc );
			if ( !$status['running'] ) {
				// The first call after exit holds the code. Later calls return -1.
				$rc = $status['exitcode'];
			}
		}
		// The exit status is known before the last bytes necessarily are.
		$this->drainRebuildPipes( $pipes, $carry, $sawRebuild, $sawUnavailable );

		foreach ( $pipes as $pipe ) {
			if ( is_resource( $pipe ) ) {
				fclose( $pipe );
			}
		}
		proc_close( $proc );

		return $rc === 0 && $sawRebuild && !$sawUnavailable;
	}

	/**
	 * @param array<int,resource> $pipes
	 * @param-out string $carry
	 */
	private function readRebuildPipes(
		array $pipes,
		string &$carry,
		bool &$sawRebuild,
		bool &$sawUnavailable
	): void {
		$read = [];
		foreach ( [ 1, 2 ] as $fd ) {
			if ( is_resource( $pipes[$fd] ) && !feof( $pipes[$fd] ) ) {
				$read[] = $pipes[$fd];
			}
		}
		if ( $read === [] ) {
			return;
		}
		$write = null;
		$except = null;
		$ready = stream_select( $read, $write, $except, 1 );
		if ( !$ready ) {
			return;
		}
		foreach ( $read as $pipe ) {
			$chunk = fread( $pipe, 8192 );
			if ( !is_string( $chunk ) || $chunk === '' ) {
				continue;
			}
			$stdout = $pipe === $pipes[1];
			$this->writeRebuildChunk( $stdout, $chunk );
			if ( $stdout ) {
				$this->noteRebuildMarkers( $chunk, $carry, $sawRebuild, $sawUnavailable );
			}
		}
	}

	/**
	 * @param array<int,resource> $pipes
	 * @param-out string $carry
	 */
	private function drainRebuildPipes(
		array $pipes,
		string &$carry,
		bool &$sawRebuild,
		bool &$sawUnavailable
	): void {
		foreach ( [ 1, 2 ] as $fd ) {
			if ( !is_resource( $pipes[$fd] ) ) {
				continue;
			}
			stream_set_blocking( $pipes[$fd], true );
			while ( !feof( $pipes[$fd] ) ) {
				$chunk = fread( $pipes[$fd], 8192 );
				if ( !is_string( $chunk ) || $chunk === '' ) {
					break;
				}
				$this->writeRebuildChunk( $fd === 1, $chunk );
				if ( $fd === 1 ) {
					$this->noteRebuildMarkers( $chunk, $carry, $sawRebuild, $sawUnavailable );
				}
			}
		}
	}

	private function writeRebuildChunk( bool $stdout, string $chunk ): void {
		fwrite( $stdout ? STDOUT : STDERR, $chunk );
	}

	/**
	 * The two phrases can be split across fread() chunks. $carry keeps the
	 * tail of the previous stdout chunk so a phrase on the boundary is still
	 * seen. Stderr is not appended: a warning between the halves would drop
	 * that tail.
	 *
	 * @param-out string $carry
	 */
	private function noteRebuildMarkers(
		string $chunk,
		string &$carry,
		bool &$sawRebuild,
		bool &$sawUnavailable
	): void {
		$rebuild = 'Rebuilding indices';
		$unavailable = 'are not available';
		$carry .= $chunk;
		if ( str_contains( $carry, $rebuild ) ) {
			$sawRebuild = true;
		}
		if ( str_contains( $carry, $unavailable ) ) {
			$sawUnavailable = true;
		}
		$keep = max( strlen( $rebuild ), strlen( $unavailable ) ) - 1;
		if ( strlen( $carry ) > $keep ) {
			$carry = substr( $carry, -$keep );
		}
	}

	/**
	 * @param object $client SMW\Elastic\Connection\Client or a stand-in with quick_ping()
	 */
	private function waitForEndpoint( $client ): bool {
		$this->output( "Waiting for the Semantic MediaWiki Elasticsearch endpoint\n" );
		$useQuickPing = $this->usesQuickPing( $client );
		$ready = false;
		// waitelastic allows 60s for the port and 300s more for the cluster.
		// This wait uses the endpoint the rebuild script itself will ping.
		$deadline = microtime( true ) + 360;
		do {
			if ( $useQuickPing ) {
				$ready = (bool)$client->quick_ping();
			} else {
				// The rebuild script calls ping(). That is HTTP when quick_ping
				// is off, and the first answer is kept for the process.
				$this->clearPingCache( $client );
				$ready = (bool)$client->ping();
			}
			if ( $ready || microtime( true ) >= $deadline ) {
				break;
			}
			sleep( 1 );
		} while ( true );
		if ( $ready ) {
			$this->output( "Semantic MediaWiki Elasticsearch endpoint is reachable\n" );
		}
		return $ready;
	}

	/**
	 * @param object $client
	 */
	private function clearPingCache( $client ): void {
		try {
			( new ReflectionProperty( $client, 'ping' ) )->setValue( null, null );
		} catch ( ReflectionException $e ) {
			$this->fatalError( "SMW Elasticsearch client ping() cannot be retried\n" );
		}
	}

	/**
	 * @param object $client
	 */
	private function usesQuickPing( $client ): bool {
		try {
			$options = ( new ReflectionProperty( $client, 'options' ) )->getValue( $client );
			if ( is_object( $options ) && method_exists( $options, 'dotGet' ) ) {
				return (bool)$options->dotGet( 'connection.quick_ping', true );
			}
		} catch ( ReflectionException $e ) {
		}

		return (bool)( $GLOBALS['smwgElasticsearchConfig']['connection']['quick_ping'] ?? true );
	}

	/**
	 * @param object $client
	 */
	private function endpointAnswers( $client ): bool {
		if ( $this->usesQuickPing( $client ) ) {
			return (bool)$client->quick_ping();
		}
		// The wait above cached a successful HTTP ping in this process.
		$this->clearPingCache( $client );
		return (bool)$client->ping();
	}

	/**
	 * @param object $client
	 */
	private function clearLegacyRebuildFlag( $client ): void {
		// $GLOBALS cannot be passed by reference on PHP 8.1+. loadSchema()
		// needs a real variable, and get()/remove() must see that same copy:
		// the one loaded at startup is stale and would restore the child's task.
		$vars = $GLOBALS;
		unset( $vars['smw.json'] );
		$setupFile = new SMW\SetupFile();
		$setupFile->loadSchema( $vars );

		$tasks = $setupFile->findIncompleteTasks( $vars );
		if ( in_array( SMW\Elastic\ElasticStore::REBUILD_INDEX_RUN_INCOMPLETE, $tasks, true ) ) {
			$this->fatalError( "Elasticsearch index was not rebuilt, the incomplete task stays\n" );
		}

		$key = SMW\Elastic\ElasticStore::REBUILD_INDEX_RUN_COMPLETE;
		// Skip the write when the key is already gone. An empty schema
		// would otherwise replace every smw_meta row.
		// The caller has already required the rebuild section in the output.
		// Drop the key only when the endpoint still answers.
		if ( $setupFile->get( $key, $vars ) !== null ) {
			if ( !$this->endpointAnswers( $client ) ) {
				$this->fatalError( "Elasticsearch index was not rebuilt, the incomplete task stays\n" );
			}
			$setupFile->remove( $key, $vars );
		}
	}
}

$maintClass = RunSmwRebuildElasticIndex::class;
require RUN_MAINTENANCE_IF_MAIN;
