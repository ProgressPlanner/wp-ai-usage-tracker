<?php
/**
 * Shared test doubles used across multiple test files.
 *
 * Loaded by tests/bootstrap.php (no -test.php suffix, so PHPUnit does not
 * auto-collect it as a test). Defining these here — rather than inside a single
 * *-test.php file — avoids depending on the order PHPUnit loads test files in.
 *
 * @package WP_AIUT
 */

use WP_AIUT\Attribution\Caller_Resolver;
use WP_AIUT\Enforcement\Enforcer;

/**
 * Resolver stub: deterministic attribution, no hooks, no backtrace.
 */
class AIUT_Stub_Resolver extends Caller_Resolver {

	/**
	 * Slug this stub attributes every call to.
	 *
	 * @var string
	 */
	private $slug;

	/**
	 * Confidence this stub reports.
	 *
	 * @var string
	 */
	private $confidence;

	/**
	 * @param string $slug       Slug to report from resolve().
	 * @param string $confidence Confidence to report.
	 */
	public function __construct( $slug = 'acme', $confidence = 'high' ) {
		$this->slug       = $slug;
		$this->confidence = $confidence;
	}

	/**
	 * No-op: the real register() wires self-ID hooks we don't want in a unit test.
	 */
	public function register() {}

	/**
	 * @return array<string,string> Fixed caller attribution.
	 */
	public function resolve() {
		return [
			'source_slug' => $this->slug,
			'source_type' => 'plugin',
			'confidence'  => $this->confidence,
		];
	}

	/**
	 * @return array<string,mixed> Fixed user attribution.
	 */
	public function resolve_user() {
		return [
			'user_id'   => 1,
			'user_role' => 'administrator',
		];
	}
}

/**
 * Enforcer stub returning a fixed block decision without touching the DB.
 */
class AIUT_Stub_Enforcer extends Enforcer {

	/**
	 * Whether should_block() returns true.
	 *
	 * @var bool
	 */
	private $block;

	/**
	 * @param bool $block Fixed decision.
	 */
	public function __construct( $block ) {
		$this->block = (bool) $block;
	}

	/**
	 * @param array<string,string> $scopes     Unused.
	 * @param string               $confidence Unused.
	 * @return bool The fixed decision.
	 */
	public function should_block( array $scopes, $confidence ) {
		return $this->block;
	}
}

/**
 * Stand-in for core's AI Client builders (WP_AI_Client_Prompt_Builder on
 * 7.0/7.1, the WP_AI_Client_Builder base on 7.2+): its __call() applies the
 * prevent filter for every proxied method, support checks included, exactly
 * like core. The class name starts with "WP_AI_Client_" on purpose, since
 * that is what Gatekeeper::is_support_check() looks for on the stack.
 *
 * Lets the support-check detection be tested on any WP version, without the
 * core builders or a provider.
 */
class WP_AI_Client_AIUT_Fake_Builder {

	/**
	 * Prevent filter this builder applies.
	 *
	 * @var string
	 */
	private $filter;

	/**
	 * @param string $filter Prevent filter name.
	 */
	public function __construct( $filter = 'wp_ai_client_prevent_prompt' ) {
		$this->filter = $filter;
	}

	/**
	 * Apply the prevent filter for any method name, like core's proxy does for
	 * is_supported*() and generate_*().
	 *
	 * @param string       $name      Method name.
	 * @param array<mixed> $arguments Arguments (unused).
	 * @return bool Whether the filter prevented the call.
	 */
	public function __call( $name, $arguments ) {
		return (bool) apply_filters( $this->filter, false, clone $this );
	}
}
