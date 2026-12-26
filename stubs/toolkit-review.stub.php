<?php
/** Optional Toolkit provider, loaded by PHPStan only. */
namespace Npcink_Abilities_Toolkit\Support;

final class Draft_Block_Contract {
	/**
	 * @param array<string,mixed> $plan Reviewed artifact.
	 * @param array<int,mixed> $blocks Bound update blocks.
	 * @return true|array<string,string>
	 */
	public static function check( string $section, array $plan, array $blocks ) {}
}

final class Media_Replacement_Review {
	/**
	 * @param array<string,mixed> $input Exact proposed adoption input.
	 * @return array<string,mixed>|null
	 */
	public static function row( array $input ): ?array {}
}

final class Plan_Review_Facts {
	/**
	 * @param array<string,mixed> $plan Validated plan.
	 * @return array<string,mixed>|null
	 */
	public static function project( string $section, array $plan ): ?array {}
}

namespace Npcink_Toolbox;

final class Provider_Workflow_Plans_Service {
	/**
	 * @param array<string,mixed> $plan Validated artifact.
	 * @param array<string,int> $limits Core batch bounds.
	 * @param array<string,mixed> $posture Core review posture.
	 * @return array<string,mixed>|null
	 */
	public static function review_facts( string $section, array $plan, array $limits, array $posture ): ?array {}
}
