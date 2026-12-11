<?php
/**
 * Tests for the Gatekeeper's pending-intent correlation registry.
 *
 * Focuses on the recency-based intent→result matching and its hardening:
 * blocked prompts must discard their intent (no result will arrive), and stale
 * intents must age out of the match window so they cannot steal a later,
 * unrelated result.
 *
 * @package WP_AIUT
 */

use WP_AIUT\Capture\Gatekeeper;

/**
 * @group capture
 *
 * The AIUT_Stub_Resolver / AIUT_Stub_Enforcer doubles live in
 * tests/class-aiut-test-doubles.php (loaded by the bootstrap).
 */
class Gatekeeper_Test extends AIUT_TestCase {

	public function set_up() {
		parent::set_up();
		Gatekeeper::reset();
	}

	public function tear_down() {
		Gatekeeper::reset();
		parent::tear_down();
	}

	/**
	 * A gatekeeper wired with stub collaborators (no enforcer unless supplied).
	 *
	 * @param Enforcer|null $enforcer Optional enforcer stub.
	 * @return Gatekeeper
	 */
	private function make_gatekeeper( $enforcer = null ) {
		// Pass a resolver + a null result-capturer sentinel is not possible (it
		// self-constructs), but the capturer is inert unless its hooks fire, so
		// constructing it is harmless here.
		return new Gatekeeper( new AIUT_Stub_Resolver(), null, $enforcer );
	}

	/**
	 * Observing a prompt records a pending intent that match_pending() returns.
	 */
	public function test_observe_records_matchable_intent() {
		$gk = $this->make_gatekeeper();

		$gk->observe_prompt( false, new stdClass() );

		$match = $gk->match_pending( null );

		$this->assertNotNull( $match );
		$this->assertSame( 'acme', $match['source_slug'] );
		$this->assertFalse( (bool) $match['finalized'] );
	}

	/**
	 * The newest un-finalised intent wins when several are pending.
	 */
	public function test_match_prefers_most_recent() {
		$gk = $this->make_gatekeeper();

		$gk->observe_prompt( false, new stdClass() );
		$first = $gk->match_pending( null );
		$gk->mark_finalized( $first['fingerprint'] );

		$gk->observe_prompt( false, new stdClass() );

		$match = $gk->match_pending( null );

		$this->assertNotNull( $match );
		$this->assertNotSame( $first['fingerprint'], $match['fingerprint'] );
	}

	/**
	 * When the Enforcer blocks, the intent is discarded so a later, unrelated
	 * result cannot be mis-paired to the blocked call.
	 */
	public function test_blocked_prompt_discards_its_intent() {
		$gk = $this->make_gatekeeper( new AIUT_Stub_Enforcer( true ) );

		$blocked = $gk->observe_prompt( false, new stdClass() );

		// The prevent filter returns true (blocked).
		$this->assertTrue( $blocked );

		// No un-finalised intent should remain to steal a subsequent result.
		$this->assertNull( $gk->match_pending( null ) );
	}

	/**
	 * A prompt already blocked by a prior filter ($prevent = true) also discards
	 * its intent — that request will not run either.
	 */
	public function test_prior_block_discards_its_intent() {
		$gk = $this->make_gatekeeper();

		$result = $gk->observe_prompt( true, new stdClass() );

		$this->assertTrue( $result );
		$this->assertNull( $gk->match_pending( null ) );
	}

	/**
	 * An intent older than the correlation window is not matched — it is left for
	 * the shutdown estimate sweep rather than stealing a later real result.
	 */
	public function test_stale_intent_ages_out_of_match_window() {
		$gk = $this->make_gatekeeper();

		// Record an intent, then backdate it well past the max-age window by
		// filtering the window down to effectively zero for this assertion.
		$gk->observe_prompt( false, new stdClass() );

		add_filter(
			'wp_aiut_match_max_age',
			static function () {
				return 0.0001; // ~0.1 ms: the just-recorded intent is already older.
			}
		);

		// Give the intent a moment to exceed even the tiny window.
		usleep( 2000 );

		$match = $gk->match_pending( null );

		$this->assertNull( $match, 'Aged-out intent must not be matched.' );

		remove_all_filters( 'wp_aiut_match_max_age' );

		// With the default window restored, the same intent is matchable again
		// (it was never finalised — just temporarily outside the window).
		$this->assertNotNull( $gk->match_pending( null ) );
	}

	/**
	 * A blocked intent stays discarded even within the match window.
	 */
	public function test_discarded_intent_not_revived_by_window() {
		$gk = $this->make_gatekeeper( new AIUT_Stub_Enforcer( true ) );

		$gk->observe_prompt( false, new stdClass() );

		// Even immediately (well within the window) there is nothing to match.
		$this->assertNull( $gk->match_pending( null ) );
	}

	/**
	 * Hook a gatekeeper's callbacks onto the core prevent filters, without the
	 * resolver/result-capturer hooks Gatekeeper::register() also wires.
	 *
	 * The plugin's own Gatekeeper (booted by the test bootstrap) is removed
	 * first: the intent registry is shared, so it would record a second intent
	 * per call. WP_UnitTestCase restores the hooks after each test.
	 *
	 * @param Gatekeeper $gk The gatekeeper.
	 * @return void
	 */
	private function hook_prevent_filters( Gatekeeper $gk ) {
		remove_all_filters( 'wp_ai_client_prevent_prompt' );
		remove_all_filters( 'wp_ai_client_prevent_embedding' );
		add_filter( 'wp_ai_client_prevent_prompt', [ $gk, 'observe_prompt' ], 10, 2 );
		add_filter( 'wp_ai_client_prevent_embedding', [ $gk, 'observe_embedding' ], 10, 2 );
	}

	/**
	 * Core applies the prevent filter for is_supported*() too. A support check
	 * makes no AI call, so it must not leave an intent behind (it would be
	 * counted as an estimated request at shutdown, or steal the next result).
	 */
	public function test_support_check_records_no_intent() {
		$gk = $this->make_gatekeeper();
		$this->hook_prevent_filters( $gk );

		$builder = new WP_AI_Client_AIUT_Fake_Builder();
		$builder->is_supported_for_text_generation();

		$this->assertSame( [], $gk->pending_intents() );
		$this->assertNull( $gk->match_pending( null ) );
	}

	/**
	 * A generating call through the same proxy still records its intent.
	 */
	public function test_generating_call_through_proxy_records_intent() {
		$gk = $this->make_gatekeeper();
		$this->hook_prevent_filters( $gk );

		$builder = new WP_AI_Client_AIUT_Fake_Builder();
		$builder->is_supported_for_text_generation();
		$builder->generate_text();

		$this->assertCount( 1, $gk->pending_intents() );
		$this->assertNotNull( $gk->match_pending( null, Gatekeeper::OPERATION_PROMPT ) );
	}

	/**
	 * A support check is never blocked, even with a breached hard limit: the
	 * block lands on the generating call (which returns a WP_Error).
	 */
	public function test_support_check_is_not_enforced() {
		$gk = $this->make_gatekeeper( new AIUT_Stub_Enforcer( true ) );
		$this->hook_prevent_filters( $gk );

		$builder = new WP_AI_Client_AIUT_Fake_Builder();

		$this->assertFalse( $builder->is_supported() );
		$this->assertTrue( $builder->generate_text() );
	}

	/**
	 * Embedding calls record an intent tagged as an embedding, which only an
	 * embedding result can match.
	 */
	public function test_embedding_intent_is_tagged_and_isolated() {
		$gk = $this->make_gatekeeper();
		$this->hook_prevent_filters( $gk );

		$builder = new WP_AI_Client_AIUT_Fake_Builder( 'wp_ai_client_prevent_embedding' );
		$builder->is_supported();
		$builder->generate_embedding();

		$this->assertCount( 1, $gk->pending_intents() );
		$this->assertNull( $gk->match_pending( null, Gatekeeper::OPERATION_PROMPT ) );

		$match = $gk->match_pending( null, Gatekeeper::OPERATION_EMBEDDING );
		$this->assertNotNull( $match );
		$this->assertSame( Gatekeeper::OPERATION_EMBEDDING, $match['operation'] );
		$this->assertSame( 'acme', $match['source_slug'] );
	}

	/**
	 * Embeddings go through the same Enforcer as prompts.
	 */
	public function test_embedding_is_enforced_by_hard_limit() {
		$gk = $this->make_gatekeeper( new AIUT_Stub_Enforcer( true ) );

		$this->assertTrue( $gk->observe_embedding( false, new stdClass() ) );
		$this->assertNull( $gk->match_pending( null ), 'A blocked embedding discards its intent.' );
	}

	/**
	 * Against the real core prompt builder (WP 7.0+): a support check leaves no
	 * intent, a generating call does. No provider is needed: with none
	 * configured, generate_text() fails after the filter with a WP_Error and no
	 * network request is made.
	 */
	public function test_core_prompt_builder_support_check() {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			$this->markTestSkipped( 'Needs the WP 7.0+ AI Client.' );
		}

		$gk = $this->make_gatekeeper();
		$this->hook_prevent_filters( $gk );

		wp_ai_client_prompt( 'hi' )->is_supported_for_text_generation();
		$this->assertSame( [], $gk->pending_intents() );

		wp_ai_client_prompt( 'hi' )->generate_text();
		$this->assertCount( 1, $gk->pending_intents() );
	}

	/**
	 * Against the real core embedding builder (WP 7.2+).
	 */
	public function test_core_embedding_builder_support_check() {
		if ( ! function_exists( 'wp_ai_client_embedding' ) ) {
			$this->markTestSkipped( 'Needs the WP 7.2+ embedding API.' );
		}

		$gk = $this->make_gatekeeper();
		$this->hook_prevent_filters( $gk );

		wp_ai_client_embedding( 'hi' )->is_supported();
		$this->assertSame( [], $gk->pending_intents() );

		wp_ai_client_embedding( 'hi' )->generate_embedding();
		$match = $gk->match_pending( null, Gatekeeper::OPERATION_EMBEDDING );
		$this->assertNotNull( $match );
	}
}
