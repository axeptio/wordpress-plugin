<?php

use Axeptio\Plugin\Distribution\Bootstrap_Composer;
use Axeptio\Plugin\Distribution\Delivery;
use Axeptio\Plugin\Distribution\Endpoint;
use Axeptio\Plugin\Distribution\Visitor;

const XPWP_CLIENT = '5f0c1a2b3c4d5e6f7a8b9c0d';

// Requests of the SDK, and the ones that only look like them.

it(
	'accepts the requests of the SDK',
	function ( string $method, string $path, array $query, array $route ) {
		$route += array( 'target' => '', 'query' => array() );
		expect( Endpoint::match( $method, str_replace( '{c}', XPWP_CLIENT, $path ), $query, XPWP_CLIENT ) )
			->toEqual( array( 'target' => str_replace( '{c}', XPWP_CLIENT, $route['target'] ) ) + $route );
	}
)->with(
	array(
		array( 'GET', 'sdk/{c}/bootstrap', array( 'axlang' => 'fr-FR', 'axv' => 'été & co', 'x' => '1' ), array( 'name' => 'bootstrap', 'query' => array( 'axlang' => 'fr-FR', 'axv' => 'été & co' ) ) ),
		array( 'GET', 'sdk/{c}/bootstrap', array( 'axlang' => "fr\r\nX: 1", 'axv' => array( 'a' ) ), array( 'name' => 'bootstrap', 'query' => array() ) ),
		array( 'GET', 'sdk/{c}/fr-FR/gdpr/v1.js', array(), array( 'name' => 'file', 'target' => '{c}/fr-FR/gdpr/v1.js' ) ),
		array( 'GET', 'sdk/gvl/minimal-gvl.csv', array(), array( 'name' => 'vendor-list' ) ),
		array( 'GET', 'consent/v2/projects/{c}/consents', array( 'canonicalId' => 'a b&c', 'other' => '1' ), array( 'name' => 'consent', 'target' => 'v2/projects/{c}/consents?canonicalId=a%20b%26c' ) ),
		array( 'POST', 'consent/v2/projects/{c}/consents', array( 'tempId' => 'x' ), array( 'name' => 'consent', 'target' => 'v2/projects/{c}/consents' ) ),
		array( 'POST', 'consent/v2/projects/{c}/data-subject/a%3Ab/ids', array(), array( 'name' => 'consent', 'target' => 'v2/projects/{c}/data-subject/a%3Ab/ids' ) ),
		array( 'POST', 'api/v1/analytics/evts', array(), array( 'name' => 'analytics', 'target' => 'v1/analytics/evts' ) ),
		array( 'GET', 'fonts/fonts.googleapis.com/css', array( 'family' => 'Source Sans 3:regular,500', 'display' => 'swap', 'x' => '1' ), array( 'name' => 'media', 'target' => 'fonts/fonts.googleapis.com/css?display=swap&family=Source%20Sans%203%3Aregular%2C500' ) ),
		array( 'GET', 'fonts/fonts.gstatic.com/s/sourcesans3/v20/a-B_1.woff2', array( 'x' => '1' ), array( 'name' => 'media', 'target' => 'fonts/fonts.gstatic.com/s/sourcesans3/v20/a-B_1.woff2' ) ),
		array( 'GET', 'favicons/favicons', array( 'domain' => 'example.com', 'sz' => '64' ), array( 'name' => 'media', 'target' => 'favicons/favicons?domain=example.com&sz=64' ) ),
		array( 'GET', 'images/2024/01/a%20b.png', array( 'w' => '124', 'h' => '12345', 'txt' => 'x', 'blur' => '1', 'auto' => 'format' ), array( 'name' => 'media', 'target' => 'images/2024/01/a%20b.png?auto=format&w=124' ) ),
		array( 'GET', 'videos/a.mp4', array( 'video-codec' => 'h264' ), array( 'name' => 'media', 'target' => 'videos/a.mp4?video-codec=h264' ) ),
	)
);

it(
	'refuses any other request',
	function ( string $method, string $path ) {
		expect( Endpoint::match( $method, str_replace( '{c}', XPWP_CLIENT, $path ), array(), XPWP_CLIENT ) )->toBeNull();
	}
)->with(
	array(
		array( 'GET', '' ),
		array( 'POST', 'sdk/{c}/bootstrap' ),
		array( 'GET', 'sdk/aaaaaaaaaaaaaaaaaaaaaaaa/bootstrap' ),
		array( 'GET', 'sdk/gvl/other.csv' ),
		array( 'DELETE', 'consent/v2/projects/{c}/consents' ),
		array( 'GET', 'consent/v2/projects/{c}/consents/' ),
		array( 'GET', 'consent/v2/projects/{c}/consents/1' ),
		array( 'POST', 'consent/v2/projects/aaaaaaaaaaaaaaaaaaaaaaaa/consents' ),
		array( 'POST', 'consent/v2/projects/{c}/data-subject/../ids' ),
		array( 'POST', 'consent/v2/projects/{c}/data-subject/%2e%2e/ids' ),
		array( 'POST', 'consent/v2/projects/{c}/data-subject/a%2Fb/ids' ),
		array( 'POST', 'consent/v2/projects/{c}/data-subject/a%0d%0ab/ids' ),
		array( 'GET', 'consent/v2/projects/{c}/data-subject/a/ids' ),
		array( 'GET', 'api/v1/analytics/evts' ),
		array( 'POST', 'api/v1/other' ),
		array( 'POST', 'images/a.png' ),
		array( 'GET', 'images/' ),
		array( 'GET', 'images/../a.png' ),
		array( 'GET', 'images/%2e%2e/a.png' ),
		array( 'GET', 'images/https%3A%2F%2Fexample.com%2Fa.png' ),
		array( 'GET', 'fonts/example.com/css' ),
		array( 'GET', 'fonts/fonts.gstatic.com/a.woff2' ),
		array( 'GET', 'favicons/other' ),
		array( 'GET', 'static/a.js' ),
	)
);

it(
	'relays the requests of this website only',
	function ( array $server, string $method, bool $is_accepted ) {
		expect( Endpoint::is_same_origin( $server, $method, 'https://Example.com/blog/manage-consent' ) )->toBe( $is_accepted );
	}
)->with(
	array(
		'its own page'                  => array( array( 'HTTP_ORIGIN' => 'https://example.com' ), 'POST', true ),
		'its own page, by referrer'     => array( array( 'HTTP_REFERER' => 'https://example.com/a?b' ), 'POST', true ),
		'a read without a source'       => array( array(), 'GET', true ),
		'a write without a source'      => array( array(), 'POST', false ),
		'another website'               => array( array( 'HTTP_ORIGIN' => 'https://evil.test', 'HTTP_REFERER' => 'https://example.com/' ), 'POST', false ),
		'another website, reading'      => array( array( 'HTTP_ORIGIN' => 'https://evil.test' ), 'GET', false ),
		'a name that starts like it'    => array( array( 'HTTP_ORIGIN' => 'https://example.com.evil.test' ), 'POST', false ),
		'another port'                  => array( array( 'HTTP_ORIGIN' => 'https://example.com:8443' ), 'POST', false ),
		'a sandboxed frame'             => array( array( 'HTTP_ORIGIN' => 'null' ), 'POST', false ),
	)
);

it(
	'recognizes the bootstrap of a project',
	function ( string $answer, bool $is_bootstrap ) {
		expect( Bootstrap_Composer::is_bootstrap( $answer, XPWP_CLIENT ) )->toBe( $is_bootstrap );
	}
)->with(
	function () {
		$answer = 'window.__axeptioDelivery={context:{protocolVersion:1,clientId:"' . XPWP_CLIENT . '",configurationId:"c",artifactVersion:"v1-a",publicationId:"p",language:"fr-FR",jurisdiction:"gdpr",fallback:false,assetBaseUrl:"https://files.example.com/"},sdk:{url:"x"}};' . "\n;(function(){})();";
		return array(
			'its own'               => array( $answer, true ),
			'of another project'    => array( str_replace( XPWP_CLIENT, 'aaaaaaaaaaaaaaaaaaaaaaaa', $answer ), false ),
			'a page of a firewall'  => array( '<html>Blocked</html>', false ),
			'nothing'               => array( '', false ),
		);
	}
);

// The visitor's address, from headers anyone can send.

it(
	'finds the address of the visitor',
	function ( array $server, string $address, ?string $country = null ) {
		$headers = Visitor::get_headers( $server );
		expect( $headers['X-Viewer-Ip'] )->toBe( $address );
		expect( $headers['X-Viewer-Country'] ?? null )->toBe( $country );
	}
)->with(
	array(
		'a direct visitor, Cloudflare ignored'   => array( array( 'REMOTE_ADDR' => '81.2.69.142', 'HTTP_CF_CONNECTING_IP' => '9.9.9.9', 'HTTP_CF_IPCOUNTRY' => 'US' ), '81.2.69.142' ),
		'another CDN'                            => array( array( 'REMOTE_ADDR' => '130.176.1.2', 'HTTP_X_FORWARDED_FOR' => '81.2.69.142' ), '81.2.69.142' ),
		'another CDN, then a local proxy'        => array( array( 'REMOTE_ADDR' => '10.0.0.3', 'HTTP_X_FORWARDED_FOR' => '192.168.1.4, 81.2.69.142, 130.176.1.2' ), '81.2.69.142' ),
		'Cloudflare'                             => array( array( 'REMOTE_ADDR' => '172.71.1.2', 'HTTP_CF_CONNECTING_IP' => '81.2.69.142', 'HTTP_CF_IPCOUNTRY' => 'GB' ), '81.2.69.142', 'GB' ),
		'Cloudflare over IPv6, unknown country'  => array( array( 'REMOTE_ADDR' => '2a06:98c5::1', 'HTTP_CF_CONNECTING_IP' => '2001:4860::8', 'HTTP_CF_IPCOUNTRY' => 'XX' ), '2001:4860::8' ),
		'just outside a Cloudflare range'        => array( array( 'REMOTE_ADDR' => '172.72.0.1', 'HTTP_CF_CONNECTING_IP' => '81.2.69.142', 'HTTP_CF_IPCOUNTRY' => 'GB' ), '172.72.0.1' ),
		'a local proxy'                          => array( array( 'REMOTE_ADDR' => '10.0.0.3', 'HTTP_X_FORWARDED_FOR' => '81.2.69.142, 10.0.0.9' ), '81.2.69.142' ),
		'a local proxy behind Cloudflare'        => array( array( 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '8.8.8.8, 172.71.1.2', 'HTTP_CF_CONNECTING_IP' => '81.2.69.142', 'HTTP_CF_IPCOUNTRY' => 'GB' ), '81.2.69.142', 'GB' ),
		'IPv4 written as IPv6'                   => array( array( 'REMOTE_ADDR' => '::ffff:81.2.69.142' ), '81.2.69.142' ),
		'not an address'                         => array( array( 'REMOTE_ADDR' => 'unix:' ), 'unknown' ),
		'a local proxy that names nobody'        => array( array( 'REMOTE_ADDR' => '10.0.0.3' ), 'unknown' ),
		'Cloudflare without the visitor'         => array( array( 'REMOTE_ADDR' => '172.71.1.2' ), 'unknown' ),
	)
);

it(
	'never forwards the WordPress session',
	function () {
		$headers = Visitor::get_headers(
			array(
				'HTTP_COOKIE'        => 'wordpress_logged_in=1',
				'HTTP_AUTHORIZATION' => 'Basic x',
				'HTTP_USER_AGENT'    => "Mozilla\r\nX: 1",
				'CONTENT_TYPE'       => 'text/plain;charset=UTF-8',
			)
		);
		expect( $headers )->toBe( array( 'User-Agent' => '', 'Content-Type' => 'text/plain;charset=UTF-8', 'X-Viewer-Ip' => 'unknown' ) );
	}
);

// The Google defaults, in the text another repository generates.

it(
	'recognizes a bootstrap that denies the Google consent types',
	function ( string $settings, bool $is_denied ) {
		$bootstrap = ';(function(){var r=(H)({});if(!r)return;r.run("connectors/google-consent-mode:defaults",["connectors/google-consent-mode:defaults","signal-queue:dataLayer"],[],function(bootstrap){;(F)(bootstrap,' . $settings . ');});r.run("other",[],[],function(b){;(F)(b,{ad_storage:"denied",ad_user_data:"denied",ad_personalization:"denied",analytics_storage:"denied"});});r.done();})();';
		expect( Delivery::denies_google_types( $bootstrap ) )->toBe( $is_denied );
	}
)->with(
	array(
		'all denied'         => array( '{queues:["dataLayer"],commands:[{wait_for_update:500,ad_storage:"denied",ad_user_data:"denied",ad_personalization:"denied",analytics_storage:"denied"}],sets:[]}', true ),
		'no default'         => array( '{queues:["dataLayer"],commands:[{wait_for_update:500}],sets:[]}', false ),
		'one granted'        => array( '{queues:["dataLayer"],commands:[{wait_for_update:500,ad_storage:"denied",ad_user_data:"denied",ad_personalization:"denied",analytics_storage:"granted"}],sets:[]}', false ),
		'one country only'   => array( '{queues:["dataLayer"],commands:[{wait_for_update:500,region:["FR"],ad_storage:"denied",ad_user_data:"denied",ad_personalization:"denied",analytics_storage:"denied"}],sets:[]}', false ),
		'another data layer' => array( '{queues:["other"],commands:[{wait_for_update:500,ad_storage:"denied",ad_user_data:"denied",ad_personalization:"denied",analytics_storage:"denied"}],sets:[]}', false ),
	)
);

it(
	'does not take another fragment for the Google defaults',
	function () {
		expect( Delivery::denies_google_types( 'r.run("other",["connectors/google-consent-mode:defaults"],[],function(b){;(F)(b,{queues:["dataLayer"],commands:[{ad_storage:"denied",ad_user_data:"denied",ad_personalization:"denied",analytics_storage:"denied"}]});});' ) )->toBeFalse();
	}
);
