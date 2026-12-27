<?php
/** Fixed examples when running without the installed Toolkit candidate. */
namespace Npcink_Abilities_Toolkit\Support;

if ( getenv( 'NPCINK_TEST_TOOLKIT_DIR' ) ) {
	require_once getenv( 'NPCINK_TEST_TOOLKIT_DIR' ) . '/includes/Support/Plan_Review_Facts.php';
} else {
	$GLOBALS['plan_review_count'] = 0;
	final class Plan_Review_Facts {
		public static function project( string $section, array $plan ): ?array {
			++$GLOBALS['plan_review_count'];
			$examples = json_decode( file_get_contents( __DIR__ . '/plan-review-examples.json' ), true );
			$key = $section;
			if ( 'block_theme_site' === $section && 'customize_template_layout' === ( $plan['intent'] ?? null ) ) {
				$key = 'homepage_landing' === $plan['layout_profile'] ? 'block_theme_homepage_layout' : 'block_theme_layout';
			}
			return $examples[ $key ] ?? null;
		}
	}
}

// Compare all paired outputs against the original Core snapshots, before persistence.
if ( getenv( 'NPCINK_TEST_TOOLKIT_DIR' ) ) {
	$examples = json_decode( file_get_contents( __DIR__ . '/plan-review-examples.json' ), true, 512, JSON_THROW_ON_ERROR );
	$project = new \ReflectionMethod( $stack['service'], 'plan_review_context' );
	$project->setAccessible( true );
	foreach ( $examples as $key => $expected ) {
		$section = 0 === strpos( $key, 'block_theme_' ) ? 'block_theme_site' : $key;
		$slug = 'article_optimization' === $section ? 'article-optimization-apply' : str_replace( '_', '-', $section );
		if ( 'article_optimization' === $section ) {
			$sample = array( 'artifact_type' => 'article_optimization_apply_plan', 'version' => 1, 'post' => array( 'post_id' => 8 ), 'source_recipe_ref' => 'article-optimization', 'summary' => array( 'safe_apply_supported' => array( 'update_excerpt' ) ) );
		} elseif ( 'article_audio_adoption' === $section ) {
			$sample = array( 'artifact_type' => 'article_audio_adoption_plan.v1', 'write_actions' => array( array( 'input' => array( 'post_id' => 8, 'audio_kind' => 'narration', 'audio_url' => 'https://example.test/clip.mp3', 'duration_seconds' => 5.2, 'import_media' => true ) ) ) );
		} else {
			$fixture = 'npcink_governance_core_fail_closed_' . $key . '_plan';
			$sample = $fixture();
		}
		$actual = $project->invoke( $stack['service'], 'npcink-abilities-toolkit/build-' . $slug . '-plan', $sample );
		npcink_governance_core_fail_closed_assert( is_array( $actual ) && $expected === ( $actual[ $section ] ?? null ), 'Preserve the complete pre-migration review: ' . $key );
	}
}
