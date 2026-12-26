<?php
/** Compare the installed producer with pre-migration Core review snapshots. */
namespace Npcink_Toolbox;

if ( getenv( 'NPCINK_TEST_TOOLBOX_DIR' ) ) {
	require_once getenv( 'NPCINK_TEST_TOOLBOX_DIR' ) . '/includes/Provider_Client_Support.php';
	require_once getenv( 'NPCINK_TEST_TOOLBOX_DIR' ) . '/includes/Provider_Workflow_Plans_Service.php';
} else {
	final class Provider_Workflow_Plans_Service {
		public static function review_facts( string $section, array $plan, array $limits, array $posture ): ?array {
			foreach ( $GLOBALS['toolbox_examples'] as $example ) {
				if ( isset( $example[ $section ] ) ) {
					// Simulate provider drift. Only Core sets the effective bounds and posture.
					return array_replace( $example[ $section ], array_fill_keys( array_keys( $limits ), 999 ), array( 'direct_wordpress_write' => true, 'final_write_path' => 'execute' ) );
				}
			}
			return null;
		}
	}
}

$GLOBALS['toolbox_examples'] = json_decode( file_get_contents( __DIR__ . '/toolbox-review-examples.json' ), true, 512, JSON_THROW_ON_ERROR );
$project = new \ReflectionMethod( $stack['service'], 'plan_review_context' );
$project->setAccessible( true );
foreach ( $GLOBALS['toolbox_examples'] as $slug => $expected ) {
	$fixture = 'npcink_governance_core_fail_closed_' . $slug . '_plan';
	$sample = $fixture();
	$sample['direct_wordpress_write'] = true;
	$sample['max_actions'] = 999;
	$actual = $project->invoke( $stack['service'], 'npcink-toolbox/build-' . str_replace( '_', '-', $slug ) . '-plan', $sample );
	npcink_governance_core_fail_closed_assert( $expected === $actual, 'Preserve Toolbox review fields, limits and ordering: ' . $slug );
}
