<?php
/**
 * WP-CLI: wp onebet check [--as=<id|login>]  Datenbank und Schnittstelle prüfen
 *         wp onebet join <runde|all> <user>      Benutzer in Runde(n) eintragen
 */
if (!defined('ABSPATH')) {
	exit;
}

WP_CLI::add_command('onebet check', function ($args, $assoc) {
	global $wpdb;
	WP_CLI::log('onebet ' . ONEBET_VERSION . ', DB-Schema ' . get_option('onebet_db_version'));
	foreach (array('rounds', 'matches', 'members', 'tips', 'bonus', 'bonus_answers') as $t) {
		$n = $wpdb->get_var('SELECT COUNT(*) FROM ' . onebet_t($t));
		WP_CLI::log(sprintf('  %-22s %s', onebet_t($t), $n === null ? 'FEHLT: ' . $wpdb->last_error : $n . ' Zeilen'));
	}
	WP_CLI::log('Übernahme aus 1.x: ' . wp_json_encode(get_option('onebet_migrated_v1')));
	foreach (onebet_rounds_all() as $r) {
		$m = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . onebet_t('matches') . ' WHERE round_id = %s', $r['id']));
		WP_CLI::log(sprintf('  Runde %s „%s“: Besitzer %d, %d Mitglieder, %d Spiele', $r['id'], $r['name'], $r['owner_id'], $r['member_count'], $m));
	}
	$u = get_user_by(is_numeric($assoc['as'] ?? '') ? 'id' : 'login', $assoc['as'] ?? '');
	if (!$u) {
		$admins = get_users(array('role' => 'administrator', 'number' => 1));
		$u      = $admins ? $admins[0] : null;
	}
	if (!$u) {
		WP_CLI::warning('Kein Benutzer für den Schnittstellen-Test gefunden.');
		return;
	}
	wp_set_current_user($u->ID);
	$rounds = onebet_rounds_all();
	$req    = new WP_REST_Request('GET', '/onebet/v2/state');
	if ($rounds) {
		$req->set_param('round', $rounds[0]['id']);
	}
	$res  = rest_do_request($req);
	$data = $res->get_data();
	if ($res->is_error()) {
		WP_CLI::error('Schnittstelle /onebet/v2/state als ' . $u->user_login . ': HTTP ' . $res->get_status() . ' ' . wp_json_encode($data), false);
	} else {
		WP_CLI::success(sprintf('Schnittstelle als %s: %d Runden, gewählte Runde mit %d Spielen, Mitglied: %s, Antwort %d KB',
			$u->user_login, count($data['rounds']), $data['round'] ? count($data['round']['matches']) : 0,
			$data['round'] && in_array((string) $u->ID, array_column($data['round']['members'], 'id'), true) ? 'ja' : 'nein',
			round(strlen(wp_json_encode($data)) / 1024)));
	}
	WP_CLI::log('REST-Adresse für die App: ' . rest_url('onebet/v2/'));
});

WP_CLI::add_command('onebet join', function ($args) {
	list($round, $user) = $args + array('', '');
	$u = get_user_by(is_numeric($user) ? 'id' : 'login', $user);
	if (!$u) {
		WP_CLI::error('Benutzer nicht gefunden.');
	}
	$ids = $round === 'all' ? array_column(onebet_rounds_all(), 'id') : array($round);
	foreach ($ids as $id) {
		if (!onebet_round_get($id)) {
			WP_CLI::warning("Runde $id nicht gefunden.");
			continue;
		}
		onebet_member_add($id, $u->ID);
		WP_CLI::log("$u->user_login spielt jetzt in $id mit.");
	}
});
