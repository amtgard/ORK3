<?php
/* Plain words for roles and permission areas, shared by Admin_roles.tpl and
   Admin_role_guide.tpl so a role is described the same way wherever it appears. */

/** One line on what a role is for. Built-in roles by name; a kingdom's own by its description. */
$acRoleWords = static function (array $role, bool $atPark = false): string {
	$builtIn = [
		'monarch'          => $atPark ? 'Everything at the park' : 'Everything in the kingdom',
		'regent'           => $atPark ? 'Everything at the park' : 'Everything in the kingdom',
		'prime_minister'   => $atPark ? 'Everything at the park' : 'Everything in the kingdom',
		'champion'         => 'Enter and correct attendance',
		'gmr'              => 'Qualification tests, waivers and attendance',
		'award_manager'    => 'Give awards and handle recommendations',
		'event_coordinator' => 'Create and run events, and take attendance',
		'attendance_clerk' => 'Enter and correct attendance',
		'treasurer'        => 'Dues, treasury and credit checks',
		'heraldry_manager' => 'Upload and remove heraldry',
	];
	if ((int)($role['KingdomId'] ?? 0) === 0 && isset($builtIn[$role['Name'] ?? ''])) {
		return $builtIn[$role['Name']];
	}
	return trim((string)($role['Description'] ?? ''));
};

/* Permission category => what a person would call it, in reading order. */
$acAreas = [
	'event'     => 'Events and attendance',
	'award'     => 'Awards and recommendations',
	'player'    => 'Player records',
	'financial' => 'Dues and treasury',
	'heraldry'  => 'Heraldry and banners',
	'survey'    => 'Surveys',
	'officer'   => 'Officers',
	'auth'      => 'Giving other people access',
	'config'    => 'Details, parks and tests',
];

/**
 * Permissions grouped by area, leaving out what no role here can use: installation-wide
 * ones, the two only the ORK team can do, and at a park the kingdom's own.
 * @return array<string, array<string, array>>  category => [key => definition]
 */
$acPermsByArea = static function (array $permissions, bool $atPark = false) use ($acAreas): array {
	$groups = array_fill_keys(array_keys($acAreas), []);
	foreach ($permissions as $key => $def) {
		if ($def[2] === 'global' || in_array($key, ['kingdom.park.create', 'kingdom.park.claim'], true) || ($atPark && $def[2] === 'kingdom')) {
			continue;
		}
		$groups[$def[3]][$key] = $def;
	}
	return array_filter($groups);
};
