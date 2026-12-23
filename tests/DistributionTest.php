<?php

use Axeptio\Plugin\Distribution\Bootstrap_Composer;
use Axeptio\Plugin\Distribution\Canonical_Json;
use Axeptio\Plugin\Distribution\File_Cache;
use Axeptio\Plugin\Distribution\Origin;
use Axeptio\Plugin\Distribution\Package_Reader;
use Axeptio\Plugin\Distribution\Refusal;
use Axeptio\Plugin\Distribution\Verifier;

const XPWP_DISTRIBUTION = __DIR__ . '/fixtures/distribution/';
const XPWP_SCENARIO     = XPWP_DISTRIBUTION . 'fixtures/consumer/';

/**
 * Read a JSON fixture.
 */
function xpwp_fixture( string $file ): array {
	return json_decode( file_get_contents( XPWP_DISTRIBUTION . $file ), true, 512, JSON_THROW_ON_ERROR );
}

function xpwp_test_anchor(): array {
	$anchor = xpwp_fixture( 'vectors/test-publisher.trust-anchor.json' );
	return array( $anchor['kid'] => $anchor['jwk'] );
}

/**
 * An origin that answers from a list of files instead of the network.
 */
function xpwp_test_origin() {
	$hosts = array(
		'files'     => 'https://files.example.com/',
		'bootstrap' => 'https://sdk.example.com/',
		'consent'   => 'https://consent.example.com/',
		'api'       => 'https://api.example.com/',
	);
	return new class( $hosts + array( 'anchors' => xpwp_test_anchor() ) ) extends Origin {
		public $store    = array();
		public $answer   = null;
		public $requests = array();

		public function read( string $key, ?int $bytes = null ): string {
			$this->requests[] = $key;
			if ( ! isset( $this->store[ $key ] ) ) {
				throw ( new Refusal( 'missing', 'absent' ) )->at( $key );
			}
			$content = $this->store[ $key ];
			return null === $bytes ? $content : substr( $content, 0, $bytes + 1 );
		}

		public function ask_bootstrap( string $client_id, array $headers, array $query ): string {
			if ( null === $this->answer ) {
				throw new Refusal( 'unavailable', 'down' );
			}
			return $this->answer;
		}

		public function load_step( array $step ): void {
			$this->store = array_map(
				function ( string $file ): string {
					return file_get_contents( XPWP_SCENARIO . $file );
				},
				$step['store']
			);
		}
	};
}

beforeEach(
	function () {
		$GLOBALS['xpwp_test_options'] = array();
		$this->scenario               = xpwp_fixture( 'fixtures/consumer/scenario.json' );
		$this->folder                 = sys_get_temp_dir() . '/xpwp-' . bin2hex( random_bytes( 6 ) );
		$this->origin                 = xpwp_test_origin();

		$this->reader   = function (): Package_Reader {
			return new Package_Reader( $this->scenario['clientId'], $this->origin, File_Cache::open( array( $this->folder ) ) );
		};
		$this->activate = function ( int $step ): Package_Reader {
			$this->origin->load_step( $this->scenario['steps'][ $step ] );
			$reader = ( $this->reader )();
			expect( $reader->refresh() )->toBe( array() );
			return $reader;
		};
		$this->compose  = function ( Package_Reader $reader ): ?string {
			$this->composer = new Bootstrap_Composer( $this->scenario['clientId'], $this->origin, $reader );
			return $this->composer->compose( 'https://www.example.com/manage-consent', array() );
		};
	}
);

afterEach(
	function () {
		File_Cache::remove( $this->folder );
	}
);

/**
 * Read the delivery envelope out of a composed script.
 */
function xpwp_envelope( string $script ): array {
	expect( preg_match( '/^window\.__axeptioDelivery=(.*);$/m', $script, $matches ) )->toBe( 1 );
	return json_decode( $matches[1], true, 512, JSON_THROW_ON_ERROR );
}

// Contract vectors.

it(
	'prints the canonical form of the vectors',
	function () {
		$vectors = xpwp_fixture( 'vectors/canonicalization.json' );
		foreach ( $vectors['cases'] as $case ) {
			expect( Canonical_Json::encode( Canonical_Json::decode( $case['input'] ) ) )->toBe( $case['canonical'] );
		}
		foreach ( $vectors['numbers'] as $number ) {
			expect( Canonical_Json::encode( unpack( 'E', hex2bin( $number['ieee'] ) )[1] ) )->toBe( $number['canonical'] );
		}
		foreach ( $vectors['rejects'] as $reject ) {
			expect(
				function () use ( $reject ) {
					Canonical_Json::encode( Canonical_Json::decode( $reject['input'] ) );
				}
			)->toThrow( JsonException::class );
		}
		foreach ( $vectors['numberRejects'] as $ieee ) {
			expect(
				function () use ( $ieee ) {
					Canonical_Json::encode( unpack( 'E', hex2bin( $ieee ) )[1] );
				}
			)->toThrow( InvalidArgumentException::class );
		}
	}
);

it(
	'reaches the outcome of every signed vector',
	function ( array $case ) {
		$json     = file_get_contents( XPWP_DISTRIBUTION . 'vectors/' . $case['file'] );
		$verifier = new Verifier( xpwp_test_anchor() );
		try {
			if ( 'routing-snapshot' === $case['kind'] ) {
				$verifier->routing_snapshot( $json, $case['expect']['clientId'], $case['expect']['lastGoodRevision'] );
			} else {
				$verifier->descriptor_set( $json, $case['expect']['clientId'] );
			}
			$outcome = 'ok';
		} catch ( Refusal $refusal ) {
			$outcome = $refusal->to_array()['reason'];
		}
		expect( $outcome )->toBe( $case['outcome'] );
	}
)->with(
	function () {
		foreach ( xpwp_fixture( 'vectors/cases.json' )['cases'] as $case ) {
			yield $case['file'] => array( $case );
		}
	}
);

it(
	'accepts the asset vectors and refuses the tampered ones',
	function () {
		$set    = ( new Verifier( xpwp_test_anchor() ) )->descriptor_set( file_get_contents( XPWP_DISTRIBUTION . 'vectors/descriptor-set.valid.json' ), '5f0c1a2b3c4d5e6f7a8b9c0d' );
		$named  = $set->descriptors[0];
		$refs   = array_column( array_merge( array( $named->sdk, $named->bootstrap, $named->report ), $named->lazyAssets ), null, 'path' );
		$assets = xpwp_fixture( 'vectors/assets.json' );
		foreach ( array_merge( $assets['assets'], $assets['tampered'] ) as $asset ) {
			expect( Verifier::matches( $asset['text'], $refs[ $asset['path'] ] ) )->toBe( 'ok' === $asset['outcome'] );
		}
	}
);

it(
	'runs the consumer scenario',
	function ( bool $is_one_process ) {
		$reader = ( $this->reader )();
		foreach ( $this->scenario['steps'] as $step ) {
			$this->origin->load_step( $step );
			// A WordPress website starts from the stored state on each run.
			$reader   = $is_one_process ? $reader : ( $this->reader )();
			$failures = $reader->refresh();

			$package = $reader->select( implode( '/', $this->scenario['selection'] ) );
			$bytes   = $reader->get_asset( "{$this->scenario['clientId']}/fr-FR/gdpr/{$package->bootstrap->path}" );

			expect( $package->artifactVersion )->toBe( $step['serves']['artifactVersion'], $step['name'] );
			expect( Verifier::integrity( $bytes ) )->toBe( $step['serves']['bootstrap'], $step['name'] );
			expect(
				array_map(
					function ( array $failure ): array {
						return array(
							'reason' => $failure['reason'],
							'key'    => $failure['key'],
						);
					},
					$failures
				)
			)->toBe( array_filter( array( $step['failure'] ) ), $step['name'] );
		}
	}
)->with( array( 'one process' => true, 'one process per step' => false ) );

// Pinned keys.

it(
	'pins keys that match their ids, and no test key',
	function () {
		foreach ( array( Origin::PRODUCTION, Origin::STAGING ) as $origin ) {
			new Origin( $origin );
			expect( $origin['anchors'] )->not->toHaveKey( Origin::TEST_ONLY_KID );
		}
		expect( array_key_first( xpwp_test_anchor() ) )->toBe( Origin::TEST_ONLY_KID );
		new Verifier( array( 'other' => Origin::STAGING['anchors']['lsnz0X3AuTnOehgZwIGpFszoYVrE2kjmru4KrnvvLpQ'] ) );
	}
)->throws( InvalidArgumentException::class );

// The answer of the Worker.

it(
	'serves the package the Worker chose, from the first party',
	function () {
		$reader               = ( $this->activate )( 0 );
		$this->origin->answer = file_get_contents( XPWP_DISTRIBUTION . 'worker-answer.js' );

		$script = ( $this->compose )( $reader );
		$base   = 'https://www.example.com/manage-consent/sdk/5f0c1a2b3c4d5e6f7a8b9c0d/fr-FR/gdpr/';

		expect( $script )->toStartWith( '(window.axeptioSettings=window.axeptioSettings||{}).proxyBaseUrl="https://www.example.com/manage-consent";' . "\n" );
		expect( $script )->toEndWith( ";\n/* bootstrap */window.__bootstrap=1;\n" );
		expect( xpwp_envelope( $script ) )->toEqual(
			array(
				'context' => array(
					'protocolVersion' => 1,
					'clientId'        => '5f0c1a2b3c4d5e6f7a8b9c0d',
					'configurationId' => '5f0c1a2b3c4d5e6f7a8b9c0e',
					'artifactVersion' => 'v1-3f9a0c2e',
					'publicationId'   => 'v1-3f9a0c2e',
					'language'        => 'fr-FR',
					'jurisdiction'    => 'gdpr',
					'regulation'      => 'gdpr',
					'country'         => 'FR',
					'subdivision'     => '75',
					'fallback'        => false,
					'assetBaseUrl'    => $base,
				),
				'sdk'     => array(
					'url'       => $base . 'v1-3f9a0c2e.js',
					'integrity' => 'sha384-MDoLKmBSuvojs1tXc3ktXHajjb2ZZLtfGCz1JcwFHMUpHxi6BlSJY8SodkSthW+x',
				),
			)
		);
		expect( $this->composer->get_failures() )->toBe( array() );
	}
);

it(
	'uses the signed fallback when the answer is not valid',
	function ( ?string $search, string $replace ) {
		$reader = ( $this->activate )( 0 );
		if ( null !== $search ) {
			$answer               = file_get_contents( XPWP_DISTRIBUTION . 'worker-answer.js' );
			$this->origin->answer = str_replace( $search, $replace, $answer );
			expect( $this->origin->answer )->not->toBe( $answer );
		}

		$script = ( $this->compose )( $reader );
		expect( xpwp_envelope( $script )['context'] )->toMatchArray(
			array(
				'artifactVersion' => 'v1-3f9a0c2e',
				'fallback'        => true,
			)
		)->not->toHaveKey( 'country' );
		expect( $this->composer->get_failures() )->toHaveCount( 1 );
	}
)->with(
	array(
		'no answer'              => array( null, '' ),
		'an HTML page'           => array( 'window.__axeptioDelivery=', '<html>' ),
		'an expression'          => array( 'fallback:false', 'fallback:alert(1)' ),
		'code after the literal' => array( '}};', '}};alert(1);' ),
		'another client'         => array( 'clientId:"5f0c1a2b3c4d5e6f7a8b9c0d"', 'clientId:"aaaaaaaaaaaaaaaaaaaaaaaa"' ),
		'another configuration'  => array( '9c0e"', '9c0f"' ),
		'a path traversal'       => array( 'artifactVersion:"v1-3f9a0c2e"', 'artifactVersion:".."' ),
	)
);

it(
	'drops an invalid optional field and keeps the rest',
	function () {
		$reader               = ( $this->activate )( 0 );
		$this->origin->answer = str_replace( 'country:"FR"', 'country:"</script>, a:{b:1}"', file_get_contents( XPWP_DISTRIBUTION . 'worker-answer.js' ) );

		$script = ( $this->compose )( $reader );
		expect( $script )->not->toContain( '</script' );
		expect( xpwp_envelope( $script )['context'] )->toMatchArray( array( 'regulation' => 'gdpr', 'fallback' => false ) )->not->toHaveKey( 'country' );
		expect( $this->composer->get_failures()[0]['detail'] )->toContain( 'country' );
	}
);

it(
	'serves the last good package, and asks for a refresh, when the Worker names a newer version',
	function () {
		$reader = ( $this->activate )( 0 );
		$this->origin->load_step( $this->scenario['steps'][8] );
		$this->origin->requests = array();
		$this->origin->answer   = str_replace( 'v1-3f9a0c2e', 'v1-7c1d2e3f', file_get_contents( XPWP_DISTRIBUTION . 'worker-answer.js' ) );

		expect( xpwp_envelope( ( $this->compose )( $reader ) )['context'] )->toMatchArray(
			array(
				'artifactVersion' => 'v1-3f9a0c2e',
				'country'         => 'FR',
			)
		);
		expect( $this->composer->needs_refresh() )->toBeTrue();
		expect( $this->composer->is_fallback() )->toBeFalse();
		expect( $this->origin->requests )->toBe( array() );
	}
);

it(
	'returns no script when nothing was verified',
	function () {
		$this->origin->answer = file_get_contents( XPWP_DISTRIBUTION . 'worker-answer.js' );
		expect( ( $this->compose )( ( $this->reader )() ) )->toBeNull();
	}
);

// The folder, which the web server, other plugins and the merchant can change too.

it(
	'repairs altered files and deletes foreign ones on a refresh',
	function () {
		$reader = ( $this->activate )( 0 );
		$files  = "{$this->folder}/sdk/{$this->scenario['clientId']}/fr-FR/gdpr/";
		file_put_contents( $files . 'v1-3f9a0c2e.js', 'altered' );
		file_put_contents( $files . 'shell.php', '<?php' );

		expect( $reader->refresh() )->toBe( array() );
		expect( file_get_contents( $files . 'v1-3f9a0c2e.js' ) )->toBe( file_get_contents( XPWP_SCENARIO . 'objects/v1-3f9a0c2e/v1-3f9a0c2e.js' ) );
		expect( file_exists( $files . 'shell.php' ) )->toBeFalse();
	}
);

it(
	'never serves an altered bootstrap',
	function () {
		$reader = ( $this->activate )( 0 );
		file_put_contents( "{$this->folder}/sdk/{$this->scenario['clientId']}/fr-FR/gdpr/v1-3f9a0c2e.bootstrap.js", 'altered' );

		expect( ( $this->compose )( $reader ) )->toBeNull();
		expect( $this->composer->needs_refresh() )->toBeTrue();
	}
);

it(
	'deletes a version seven days after the routing stopped naming it',
	function () {
		( $this->activate )( 0 );
		$old = "{$this->folder}/sdk/{$this->scenario['clientId']}/fr-FR/gdpr/v1-3f9a0c2e.js";
		( $this->activate )( 8 );
		expect( file_exists( $old ) )->toBeTrue();

		$GLOBALS['xpwp_test_options'][ Package_Reader::OPTION ]['unrouted_since']['v1-3f9a0c2e'] -= WEEK_IN_SECONDS;
		( $this->activate )( 8 );
		expect( file_exists( $old ) )->toBeFalse();
		expect( file_exists( dirname( $old ) . '/v1-7c1d2e3f.js' ) )->toBeTrue();
		expect( file_exists( dirname( $old ) . '/chunks/view.lazy-0a1b2c3d.js' ) )->toBeTrue();
	}
);

it(
	'leaves a folder it did not create alone',
	function () {
		mkdir( $this->folder );
		file_put_contents( $this->folder . '/index.html', 'mine' );

		expect( File_Cache::open( array( $this->folder ) ) )->toBeNull();
		expect( File_Cache::remove( $this->folder ) )->toBeFalse();
		expect( scandir( $this->folder ) )->toBe( array( '.', '..', 'index.html' ) );

		unlink( $this->folder . '/index.html' );
		rmdir( $this->folder );
	}
);

it(
	'writes no file a web server could run',
	function ( string $key ) {
		File_Cache::open( array( $this->folder ) )->write( $key, 'content' );
	}
)->with( array( 'client/a.php', 'client/a.php.js', 'client/.htaccess', '../a.js', 'client/a.html' ) )->throws( Refusal::class );
