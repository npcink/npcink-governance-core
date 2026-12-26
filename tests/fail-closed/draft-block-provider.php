<?php
/** Paired checks use Toolkit. The standalone double recognizes only fixed examples. */
namespace Npcink_Abilities_Toolkit\Support;

if ( getenv( 'NPCINK_TEST_TOOLKIT_DIR' ) ) {
	require_once getenv( 'NPCINK_TEST_TOOLKIT_DIR' ) . '/includes/Support/Draft_Block_Contract.php';
} else {
	final class Draft_Block_Contract {
		public static function check( string $section, array $plan, array $blocks ) {
			$article = 'article_block' === $section;
			$fixture = $article ? npcink_governance_core_fail_closed_article_block_plan() : npcink_governance_core_fail_closed_pattern_page_plan();
			return $fixture === $plan ? true : array( 'reason' => $article ? 'article_class' : 'pattern_class' );
		}
	}
}
