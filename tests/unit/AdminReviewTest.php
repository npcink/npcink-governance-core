<?php
/**
 * Exercise review rendering with no live site or form submission.
 *
 * @package NpcinkGovernanceCore
 */

namespace Npcink\GovernanceCore\Admin {
	function esc_html__( $text, $domain ) { return htmlspecialchars( $text ); }
	function esc_html( $text ) { return htmlspecialchars( $text ); }
	function esc_url( $url ) { return htmlspecialchars( $url ); }
	function admin_url( $path ) { return '/' . $path; }
	function add_query_arg( $args, $url, $base = null ) {
		return null === $base ? $url . '?' . http_build_query( $args ) : $base . '&' . http_build_query( array( $args => $url ) );
	}
	function esc_attr( $text ) { return htmlspecialchars( $text ); }
	function sanitize_html_class( $text ) { return sanitize_key( $text ); }
	function wp_nonce_field( $action ) { echo esc_attr( $action ); }
}

namespace NpcinkGovernanceCore\Tests\Unit {
	use Npcink\GovernanceCore\Admin\Admin_Page;
	use PHPUnit\Framework\TestCase;

	/** Unexpected list, filter and audit reads fail because the fixture has no such methods. */
	final class AdminReviewTest extends TestCase {
		public function test_pending_detail_shows_the_change_before_one_decision(): void {
			$class = new \ReflectionClass( Admin_Page::class );
			$page  = $class->newInstanceWithoutConstructor();
			$method = $class->getMethod( 'render_proposal_summary_panel' );
			$method->setAccessible( true );
			$proposal = array(
				'proposal_id' => 'demo',
				'display_id'  => 'R-12',
				'status'      => 'pending',
				'ability_id'  => 'npcink-abilities-toolkit/create-draft',
				'input'       => array( 'title' => '<script>', 'content' => '<img onerror=bad>' ),
				'preview'     => array( 'risk' => 'high' ),
			);
			ob_start();
			try {
				$method->invoke( $page, $proposal, array(), 'overview' );
			} finally {
				$html = ob_get_clean();
			}
			$this->assertSame( 1, substr_count( $html, '<form' ) );
			$this->assertStringContainsString( '&lt;script&gt;', $html );
			$this->assertStringContainsString( '&lt;img onerror=bad&gt;', $html );
			$this->assertStringContainsString( 'proposal_tab=actions', $html );
			$this->assertStringContainsString( 'high', $html );
			$this->assertStringContainsString( 'No additional warnings reported.', $html );
			$this->assertStringContainsString( 'Draft only, not published.', $html );
			$this->assertLessThan( strpos( $html, '<form' ), strpos( $html, 'Draft only' ) );
			$this->assertStringContainsString( 'Confirm rejection', $html );
			$this->assertStringContainsString( 'npcink_governance_core_decide_proposal_demo', $html );
		}

		public function test_change_brief_does_not_invent_an_original_value(): void {
			$class = new \ReflectionClass( Admin_Page::class );
			$method = $class->getMethod( 'render_change_brief' );
			$method->setAccessible( true );
			ob_start();
			try {
				$method->invoke( $class->newInstanceWithoutConstructor(), array(
					'input'   => array( 'post_id' => 816 ),
					'preview' => array( 'after_suggestion' => array( 'title' => 'New <title>' ) ),
				) );
			} finally {
				$html = ob_get_clean();
			}
			$this->assertStringContainsString( 'Post ID: 816', $html );
			$this->assertStringContainsString( 'Original value not provided', $html );
			$this->assertStringContainsString( 'New &lt;title&gt;', $html );
		}

		/** @dataProvider states */
		public function test_queue_without_proposals( int $reads, int $failed, bool $error ): void {
			$previous = $GLOBALS['wpdb'] ?? null;
			$GLOBALS['wpdb'] = (object) array( 'last_error' => '' );
			$repo = new class() {
				public $reads;
				public $failed;
				public $error;
				public function count_pending_unexpired() { return $this->reads; }
				public function count_by_status( $status ) {
					if ( 'execution_failed' !== $status ) {
						throw new \LogicException( 'Unexpected dashboard count.' );
					}
					return $this->failed;
				}
				public function count_pending_filtered( $filters ) {
					$GLOBALS['wpdb']->last_error = $this->error ? 'synthetic failure' : '';
					return 0;
				}
			};
			$repo->reads  = $reads;
			$repo->failed = $failed;
			$repo->error  = $error;
			$class = new \ReflectionClass( Admin_Page::class );
			$page  = $class->newInstanceWithoutConstructor();
			ob_start();
			try {
				foreach ( array( 'proposals', 'read_requests' ) as $field ) {
					$property = $class->getProperty( $field );
					$property->setAccessible( true );
					$property->setValue( $page, $repo );
				}
				$render = $class->getMethod( 'render_review_workbench' );
				$render->setAccessible( true );
				$render->invoke( $page );
			} finally {
				$html = ob_get_clean();
				$GLOBALS['wpdb'] = $previous;
			}
			self::assertStringNotContainsString( '<table', $html );
			self::assertStringNotContainsString( '<form', $html );
			self::assertSame( ! $error, false !== strpos( $html, 'No proposals need review.' ) );
			self::assertSame( $error, false !== strpos( $html, 'Records could not be loaded.' ) );
			self::assertSame( $reads > 0, false !== strpos( $html, 'read_request.created' ) );
			self::assertSame( $failed > 0, false !== strpos( $html, 'record_status=execution_failed' ) );
		}

		public static function states(): array {
			return array( 'empty' => array( 0, 0, false ), 'alerts' => array( 2, 1, false ), 'error' => array( 0, 0, true ) );
		}
	}
}
