<?php
/**
 * Exercise queue reads without a site or writable forms.
 *
 * @package NpcinkGovernanceCore
 */

namespace Npcink\GovernanceCore\Admin {
	function esc_html__( $text, $domain ) { return htmlspecialchars( $text ); }
	function esc_html( $text ) { return htmlspecialchars( $text ); }
	function esc_url( $url ) { return htmlspecialchars( $url ); }
	function admin_url( $path ) { return '/' . $path; }
	function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
}

namespace NpcinkGovernanceCore\Tests\Unit {
	use Npcink\GovernanceCore\Admin\Admin_Page;
	use PHPUnit\Framework\TestCase;

	/** Unexpected list, filter and audit reads fail because the fixture has no such methods. */
	final class AdminReviewTest extends TestCase {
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
