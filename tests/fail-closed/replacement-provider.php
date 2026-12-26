<?php
/** Fixed fixture provider for standalone CI. Paired runs use Toolkit itself. */
namespace Npcink_Abilities_Toolkit\Support;

if ( getenv( 'NPCINK_TEST_TOOLKIT_DIR' ) ) {
	require_once getenv( 'NPCINK_TEST_TOOLKIT_DIR' ) . '/includes/Autoloader.php';
	\Npcink_Abilities_Toolkit\Autoloader::register();
	if ( ! is_callable( array( Media_Replacement_Review::class, 'row' ) ) ) {
		throw new \RuntimeException( 'Selected Toolkit is missing the review provider.' );
	}
} else {
	final class Media_Replacement_Review {
		public static function row( array $input ): ?array {
			foreach ( $GLOBALS['core_review_fixture'] as $fixture ) {
				if ( $fixture['input'] === $input ) {
					return $fixture['row'];
				}
			}
			return null;
		}
	}
}
