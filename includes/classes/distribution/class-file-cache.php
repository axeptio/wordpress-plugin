<?php
/**
 * File Cache
 *
 * A folder of verified SDK files. Below the website's home directory, the web
 * server serves them without starting PHP.
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Distribution;

defined( 'ABSPATH' ) || exit;

/*
 * The files are written with PHP's own functions: WP_Filesystem may ask for FTP
 * credentials, and deletes a file before it moves the new one in its place. Each
 * result is checked, so PHP's warnings are not needed.
 */
// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A refusal is data; whoever prints it escapes it.

class File_Cache {

	/**
	 * File that marks a folder as created by this plugin.
	 */
	const MARKER = '.axeptio-sdk';

	/**
	 * Folder of the files, named after the SDK namespace of the proxy URLs.
	 */
	const FOLDER = '/sdk/';

	/**
	 * Folder of the icons and images. Nothing signs them, so PHP serves them, with
	 * the type they were checked for.
	 */
	const MEDIA_FOLDER = '/media/';

	/**
	 * Icons and images to keep: how many bytes, and for how long.
	 */
	const MAX_MEDIA_BYTES = 33554432;
	const MEDIA_LIFETIME  = WEEK_IN_SECONDS;

	/**
	 * File that one process at a time holds.
	 */
	const LOCK = '/.lock';

	/**
	 * Age after which a temporary file was left by an interrupted write.
	 */
	const TEMPORARY_LIFETIME = HOUR_IN_SECONDS;

	/**
	 * Apache rules: no handler runs a file, and every file is immutable.
	 */
	const HTACCESS = <<<'HTACCESS'
<FilesMatch ".">
	SetHandler default-handler
</FilesMatch>
<IfModule mod_headers.c>
	Header set X-Content-Type-Options "nosniff"
	<FilesMatch "\.(js|json)$">
		Header set Cache-Control "public, max-age=31536000, immutable"
	</FilesMatch>
</IfModule>

HTACCESS;

	/**
	 * Path of the folder, without a trailing slash.
	 *
	 * @var string
	 */
	private $root;

	/**
	 * Constructor.
	 *
	 * @param string $root Path of a folder of this plugin.
	 */
	private function __construct( string $root ) {
		$this->root = $root;
	}

	/**
	 * Get the folders that can hold the files, the preferred one first: the
	 * folder the base path names, then one PHP serves the files from.
	 *
	 * @param string $base_path Base path of the proxy URLs, with a leading slash.
	 * @return string[]
	 */
	public static function get_folders( string $base_path ): array {
		$folders = array();
		$home    = self::get_home_directory();
		if ( '' !== $home ) {
			$folders[] = $home . $base_path;
		}
		$folders[] = wp_get_upload_dir()['basedir'] . '/axeptio-sdk';
		return $folders;
	}

	/**
	 * Open the first folder this plugin can write to.
	 *
	 * A folder that exists without the marker belongs to someone else and is
	 * left alone.
	 *
	 * @param string[] $folders Paths without a trailing slash.
	 * @return self|null
	 */
	public static function open( array $folders ): ?self {
		foreach ( $folders as $folder ) {
			$is_new = ! file_exists( $folder ) && ! is_link( $folder );
			if ( ! $is_new && ! self::is_ours( $folder ) ) {
				continue;
			}

			$cache = new self( $folder );
			if ( ( ! $is_new || ( wp_mkdir_p( $folder ) && $cache->put( self::MARKER, '' ) ) ) && is_writable( $folder ) && $cache->protect() ) {
				return $cache;
			}
			if ( $is_new ) {
				self::remove( $folder );
				@rmdir( $folder );
			}
		}
		return null;
	}

	/**
	 * Remove a folder and its content, when it carries the marker.
	 *
	 * @param string $folder Path without a trailing slash.
	 * @return bool Whether the folder was removed.
	 */
	public static function remove( string $folder ): bool {
		if ( ! self::is_ours( $folder ) ) {
			return false;
		}
		foreach ( self::walk( $folder ) as $file ) {
			// The marker goes last, so an interrupted removal can be run again.
			if ( $file->getPathname() !== $folder . '/' . self::MARKER ) {
				self::delete( $file );
			}
		}
		return @unlink( $folder . '/' . self::MARKER ) && @rmdir( $folder );
	}

	/**
	 * Read a file. The bytes are not verified.
	 *
	 * @param string $key Store key.
	 * @return string|null Null when the folder has no such file.
	 */
	public function read( string $key ): ?string {
		$path = $this->root . self::FOLDER . $key;
		if ( ! self::is_allowed( $key ) || ! is_file( $path ) || is_link( $path ) ) {
			return null;
		}
		$bytes = file_get_contents( $path );
		return false === $bytes ? null : $bytes;
	}

	/**
	 * Write a verified file.
	 *
	 * @param string $key   Store key.
	 * @param string $bytes File content.
	 * @throws Refusal When the name is not allowed or the file cannot be written.
	 */
	public function write( string $key, string $bytes ): void {
		if ( ! self::is_allowed( $key ) ) {
			throw new Refusal( 'malformed', 'The file name is not allowed.', '', $key );
		}
		if ( ! wp_mkdir_p( dirname( $this->root . self::FOLDER . $key ) ) || ! $this->put( self::FOLDER . $key, $bytes ) ) {
			throw new Refusal( 'storage', 'The file could not be written.', '', $key );
		}
	}

	/**
	 * Delete every file that is not one of the given assets, byte for byte.
	 *
	 * @param array<string, \stdClass> $assets Verified asset references by store key.
	 */
	public function prune( array $assets ): void {
		$folder = $this->root . self::FOLDER;
		foreach ( is_dir( $folder ) ? self::walk( $folder ) : array() as $file ) {
			$key = substr( $file->getPathname(), strlen( $folder ) );
			if ( '.tmp' === substr( $key, -4 ) && ! $file->isLink() && $file->getMTime() > time() - self::TEMPORARY_LIFETIME ) {
				continue;
			}
			$bytes = isset( $assets[ $key ] ) ? $this->read( $key ) : null;
			if ( null === $bytes || ! Verifier::matches( $bytes, $assets[ $key ] ) ) {
				self::delete( $file );
			}
		}
	}

	/**
	 * Read an icon or an image.
	 *
	 * @param string $name Text that identifies it.
	 * @return string[]|null Content type and bytes, null when the folder does not have it.
	 */
	public function read_media( string $name ): ?array {
		$path    = $this->get_media_path( $name );
		$content = is_file( $path ) && ! is_link( $path ) ? explode( "\n", (string) file_get_contents( $path ), 2 ) : array();
		return 2 === count( $content ) ? $content : null;
	}

	/**
	 * Keep an icon or an image. The oldest ones make room for it.
	 *
	 * @param string $name  Text that identifies it.
	 * @param string $type  Content type.
	 * @param string $bytes File content.
	 */
	public function write_media( string $name, string $type, string $bytes ): void {
		if ( wp_mkdir_p( $this->root . self::MEDIA_FOLDER ) ) {
			$this->prune_media( self::MAX_MEDIA_BYTES - strlen( $bytes ) );
			$this->put( substr( $this->get_media_path( $name ), strlen( $this->root ) ), "{$type}\n{$bytes}" );
		}
	}

	/**
	 * Delete the icons and images that are too old, then the oldest ones above a size.
	 *
	 * @param int $max_bytes Size to keep.
	 */
	public function prune_media( int $max_bytes = self::MAX_MEDIA_BYTES ): void {
		$folder = $this->root . self::MEDIA_FOLDER;
		$files  = is_dir( $folder ) ? iterator_to_array( self::walk( $folder ), false ) : array();
		usort(
			$files,
			function ( \SplFileInfo $a, \SplFileInfo $b ): int {
				return (int) @$b->getMTime() <=> (int) @$a->getMTime();
			}
		);

		$size = 0;
		foreach ( $files as $file ) {
			$size += (int) @$file->getSize();
			if ( $file->isLink() || $size > $max_bytes || (int) @$file->getMTime() < time() - self::MEDIA_LIFETIME ) {
				self::delete( $file );
			}
		}
	}

	/**
	 * Wait until no other process refreshes the folder. The lock ends with the
	 * process, or when the returned handle is closed.
	 *
	 * @return resource|null Null when the file system has no locks.
	 */
	public function lock() {
		$handle = @fopen( $this->root . self::LOCK, 'c' );
		return $handle && flock( $handle, LOCK_EX ) ? $handle : null;
	}

	/**
	 * Get the path of an icon or an image.
	 *
	 * @param string $name Text that identifies it.
	 * @return string
	 */
	private function get_media_path( string $name ): string {
		return $this->root . self::MEDIA_FOLDER . hash( 'sha256', $name ) . '.media';
	}

	/**
	 * Whether a store key can be a file of the folder: JavaScript or JSON, never
	 * hidden, never a name a web server could run.
	 *
	 * @param string $key Store key.
	 * @return bool
	 */
	private static function is_allowed( string $key ): bool {
		return 1 === preg_match( '#^(?:[A-Za-z0-9_-][A-Za-z0-9._-]*/)*[A-Za-z0-9_-][A-Za-z0-9._-]*\.(?:js|json)$#D', $key )
			&& ! preg_match( '/\.(?:php[0-9]*|phtml|phar|pht)(?:[.\/]|$)/i', $key );
	}

	/**
	 * Get the directory that the home URL serves.
	 *
	 * The websites of a multisite share one directory, so they have none of their own.
	 *
	 * @return string Path without a trailing slash, empty when it is unknown.
	 */
	private static function get_home_directory(): string {
		// The options, not home_url(): translation plugins add a language to it.
		list( $home, $site ) = array_map(
			function ( string $option ): string {
				$url = get_option( $option );
				return set_url_scheme( untrailingslashit( is_string( $url ) ? $url : '' ), 'https' );
			},
			array( 'home', 'siteurl' )
		);

		$root = untrailingslashit( wp_normalize_path( ABSPATH ) );

		if ( is_multisite() || 0 !== strpos( $site . '/', $home . '/' ) ) {
			return '';
		}

		// WordPress in a subfolder of the website: the home directory is above it.
		$subfolder = substr( $site, strlen( $home ) );
		if ( '' === $subfolder ) {
			return $root;
		}
		return substr( $root, -strlen( $subfolder ) ) === $subfolder ? substr( $root, 0, -strlen( $subfolder ) ) : '';
	}

	/**
	 * Whether a folder was created by this plugin.
	 *
	 * @param string $folder Path.
	 * @return bool
	 */
	private static function is_ours( string $folder ): bool {
		return is_dir( $folder ) && ! is_link( $folder ) && is_file( $folder . '/' . self::MARKER );
	}

	/**
	 * Put the Apache rules in the folder, and an empty page instead of a file list.
	 *
	 * @return bool
	 */
	private function protect(): bool {
		foreach ( array(
			'.htaccess'  => self::HTACCESS,
			'index.html' => '',
		) as $name => $content ) {
			$path = $this->root . '/' . $name;
			if ( ( ! is_file( $path ) || file_get_contents( $path ) !== $content ) && ! $this->put( $name, $content ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Write a file in one step: a reader sees the old file or the whole new one.
	 *
	 * @param string $name  Path below the folder.
	 * @param string $bytes File content.
	 * @return bool
	 */
	private function put( string $name, string $bytes ): bool {
		$path      = $this->root . '/' . ltrim( $name, '/' );
		$temporary = $path . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';

		if ( @file_put_contents( $temporary, $bytes ) === strlen( $bytes ) ) {
			// The web server may run as another user than PHP.
			@chmod( $temporary, 0644 );
			if ( @rename( $temporary, $path ) ) {
				return true;
			}
		}
		@unlink( $temporary );
		return false;
	}

	/**
	 * List the content of a folder, without following links.
	 *
	 * @param string $folder Path.
	 * @return \Traversable<mixed, \SplFileInfo> Files before the folders that hold them.
	 */
	private static function walk( string $folder ): \Traversable {
		return new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $folder, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST,
			\RecursiveIteratorIterator::CATCH_GET_CHILD
		);
	}

	/**
	 * Delete a file, a link, or a folder when it is empty.
	 *
	 * @param \SplFileInfo $file File.
	 */
	private static function delete( \SplFileInfo $file ): void {
		if ( $file->isDir() && ! $file->isLink() ) {
			@rmdir( $file->getPathname() );
		} else {
			@unlink( $file->getPathname() );
		}
	}
}
