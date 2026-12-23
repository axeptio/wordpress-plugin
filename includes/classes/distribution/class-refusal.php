<?php
/**
 * Refusal
 *
 * Why an object of the distribution store was not accepted.
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Distribution;

defined( 'ABSPATH' ) || exit;

class Refusal extends \RuntimeException {

	/**
	 * Reason: malformed, unknown-key, bad-signature, stale-revision,
	 * identity-mismatch, digest-mismatch, missing, unavailable or storage.
	 *
	 * @var string
	 */
	private $reason;

	/**
	 * Id of the key that signed the object, when known.
	 *
	 * @var string
	 */
	private $kid;

	/**
	 * Store key of the object.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * SHA-384 of the refused bytes, when any were read.
	 *
	 * @var string
	 */
	private $digest;

	/**
	 * Constructor.
	 *
	 * @param string      $reason Reason.
	 * @param string      $detail Detail, without visitor data.
	 * @param string      $kid    Id of the signing key.
	 * @param string      $key    Store key of the object.
	 * @param string|null $bytes  Refused bytes.
	 */
	public function __construct( string $reason, string $detail, string $kid = '', string $key = '', ?string $bytes = null ) {
		parent::__construct( $detail );
		$this->reason = $reason;
		$this->kid    = $kid;
		$this->at( $key, $bytes );
	}

	/**
	 * Name the object that was refused.
	 *
	 * @param string      $key   Store key.
	 * @param string|null $bytes Refused bytes.
	 * @return self
	 */
	public function at( string $key, ?string $bytes = null ): self {
		$this->key    = $key;
		$this->digest = null === $bytes ? '' : Verifier::integrity( $bytes );
		return $this;
	}

	/**
	 * Get the refusal as plain data.
	 *
	 * @return array<string, string>
	 */
	public function to_array(): array {
		return array(
			'reason' => $this->reason,
			'key'    => $this->key,
			'kid'    => $this->kid,
			'digest' => $this->digest,
			'detail' => $this->getMessage(),
		);
	}
}
