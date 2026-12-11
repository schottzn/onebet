<?php
/**
 * REST-Schnittstelle onebet/v2. Alle Endpunkte verlangen eine Anmeldung (Cookie + Nonce).
 */
if (!defined('ABSPATH')) {
	exit;
}

function onebet_err($msg, $status = 400) {
	return new WP_Error('onebet', $msg, array('status' => $status));
}

/** Runde aus der URL laden; bei $manage zusätzlich Verwaltungsrecht prüfen. */
function onebet_api_round($id, $manage = false) {
	$r = onebet_valid_id((string) $id) ? onebet_round_get((string) $id) : null;
	if (!$r) {
		return onebet_err('Tipprunde nicht gefunden.', 404);
	}
	if ($manage && !onebet_can_manage($r)) {
		return onebet_err('Nur der Spielleiter darf das.', 403);
	}
	return $r;
}

function onebet_scoring_in($s) {
	$s = is_array($s) ? $s : array();
	return array('e' => (int) ($s['e'] ?? 4), 'd' => (int) ($s['d'] ?? 3), 't' => (int) ($s['t'] ?? 2));
}

/** Gesamter Stand für die App: Rundenliste und, falls gewählt, alle Daten einer Runde. */
function onebet_api_state(WP_REST_Request $req) {
	global $wpdb;
	$me     = get_current_user_id();
	$now    = onebet_now_dt();
	$joined = array_flip($wpdb->get_col($wpdb->prepare('SELECT round_id FROM ' . onebet_t('members') . ' WHERE user_id = %d', $me)));
	$rounds = array();
	foreach (onebet_rounds_all() as $r) {
		$rounds[] = array(
			'id'      => $r['id'],
			'name'    => $r['name'],
			'league'  => (string) $r['league'],
			'owner'   => (string) $r['owner_id'],
			'created' => onebet_dt_to_ms($r['created_at']),
			'members' => (int) $r['member_count'],
			'joined'  => isset($joined[$r['id']]),
		);
	}
	$out = array('me' => (string) $me, 'now' => time() * 1000, 'rounds' => $rounds, 'round' => null);
	$rid = (string) $req->get_param('round');
	$r   = onebet_valid_id($rid) ? onebet_round_get($rid) : null;
	if (!$r) {
		return $out;
	}

	$matches = array();
	foreach (onebet_matches($rid) as $m) {
		$matches[] = array('id' => $m['id']) + onebet_match_doc($m);
	}
	$bonus = array();
	foreach ($wpdb->get_results($wpdb->prepare('SELECT * FROM ' . onebet_t('bonus') . ' WHERE round_id = %s ORDER BY deadline', $rid), ARRAY_A) as $q) {
		$bonus[] = array(
			'id'       => $q['id'],
			'q'        => $q['question'],
			'points'   => (int) $q['points'],
			'deadline' => onebet_dt_to_ms($q['deadline']),
			'answer'   => (string) $q['answer'],
		);
	}
	$members = array();
	$users   = $wpdb->get_results($wpdb->prepare('SELECT m.user_id, m.joined_at, u.display_name FROM ' . onebet_t('members') . ' m LEFT JOIN ' . $wpdb->users . ' u ON u.ID = m.user_id WHERE m.round_id = %s', $rid), ARRAY_A);
	foreach ($users as $u) {
		$members[] = array('id' => (string) $u['user_id'], 'name' => (string) $u['display_name'], 'joined' => onebet_dt_to_ms($u['joined_at']));
	}
	$owner = get_userdata((int) $r['owner_id']);

	// Fremde Tipps nur für angepfiffene Spiele; vorher nur, dass getippt wurde.
	$tips = array();
	$rows = $wpdb->get_results($wpdb->prepare(
		'SELECT t.user_id, t.match_id, t.home_goals, t.away_goals, (m.kickoff <= %s) AS open
		 FROM ' . onebet_t('tips') . ' t JOIN ' . onebet_t('matches') . ' m ON m.round_id = t.round_id AND m.id = t.match_id
		 WHERE t.round_id = %s',
		$now,
		$rid
	), ARRAY_A);
	foreach ($rows as $t) {
		$show   = (int) $t['user_id'] === $me || (int) $t['open'] === 1;
		$tips[] = array((string) $t['user_id'], $t['match_id'], $show ? (int) $t['home_goals'] : null, $show ? (int) $t['away_goals'] : null);
	}
	// Fremde Bonus-Antworten erst nach Ablauf der Frist
	$answers = array();
	$rows    = $wpdb->get_results($wpdb->prepare(
		'SELECT a.user_id, a.bonus_id, a.answer, (b.deadline <= %s) AS open
		 FROM ' . onebet_t('bonus_answers') . ' a JOIN ' . onebet_t('bonus') . ' b ON b.id = a.bonus_id
		 WHERE b.round_id = %s',
		$now,
		$rid
	), ARRAY_A);
	foreach ($rows as $a) {
		if ((int) $a['user_id'] === $me || (int) $a['open'] === 1) {
			$answers[] = array((string) $a['user_id'], $a['bonus_id'], $a['answer']);
		}
	}

	$out['round'] = array(
		'id'        => $r['id'],
		'name'      => $r['name'],
		'league'    => (string) $r['league'],
		'owner'     => (string) $r['owner_id'],
		'ownerName' => $owner ? $owner->display_name : '',
		'created'   => onebet_dt_to_ms($r['created_at']),
		'scoring'   => array('e' => (int) $r['score_exact'], 'd' => (int) $r['score_diff'], 't' => (int) $r['score_tend']),
		'bonus'     => $bonus,
		'canManage' => onebet_can_manage($r),
		'matches'   => $matches,
		'members'   => $members,
		'tips'      => $tips,
		'answers'   => $answers,
	);
	return $out;
}

add_action('rest_api_init', function () {
	$auth = function () {
		return is_user_logged_in();
	};
	$route = function ($path, $method, $cb) use ($auth) {
		register_rest_route('onebet/v2', $path, array('methods' => $method, 'permission_callback' => $auth, 'callback' => $cb));
	};
	$id = '(?P<id>[A-Za-z0-9_-]{1,40})';

	$route('/state', 'GET', 'onebet_api_state');

	// Runde anlegen
	$route('/rounds', 'POST', function (WP_REST_Request $req) {
		if (!onebet_can_create()) {
			return onebet_err('Du darfst keine Tipprunden anlegen.', 403);
		}
		$name = trim((string) $req->get_param('name'));
		if ($name === '') {
			return onebet_err('Bitte einen Namen angeben.');
		}
		$rid = onebet_new_id();
		onebet_round_save($rid, array('name' => $name, 'league' => (string) $req->get_param('league'), 'owner_id' => get_current_user_id(), 'scoring' => onebet_scoring_in($req->get_param('scoring'))));
		onebet_member_add($rid, get_current_user_id());
		return array('id' => $rid);
	});

	// Runde ändern / löschen
	$route('/rounds/' . $id, 'PUT', function (WP_REST_Request $req) {
		$r = onebet_api_round($req['id'], true);
		if (is_wp_error($r)) {
			return $r;
		}
		$f = array();
		if ($req->get_param('name') !== null && trim((string) $req->get_param('name')) !== '') {
			$f['name'] = (string) $req->get_param('name');
		}
		if ($req->get_param('league') !== null) {
			$f['league'] = (string) $req->get_param('league');
		}
		if ($req->get_param('scoring') !== null) {
			$f['scoring'] = onebet_scoring_in($req->get_param('scoring'));
		}
		onebet_round_save($r['id'], $f);
		return array('ok' => true);
	});
	$route('/rounds/' . $id, 'DELETE', function (WP_REST_Request $req) {
		$r = onebet_api_round($req['id'], true);
		if (is_wp_error($r)) {
			return $r;
		}
		onebet_round_delete($r['id']);
		return array('ok' => true);
	});

	// Beitreten
	$route('/rounds/' . $id . '/join', 'POST', function (WP_REST_Request $req) {
		$r = onebet_api_round($req['id']);
		if (is_wp_error($r)) {
			return $r;
		}
		onebet_member_add($r['id'], get_current_user_id());
		return array('ok' => true);
	});

	// Spiele hinzufügen (eins oder mehrere: matches = [{md, ko, home, away}])
	$route('/rounds/' . $id . '/matches', 'POST', function (WP_REST_Request $req) {
		$r = onebet_api_round($req['id'], true);
		if (is_wp_error($r)) {
			return $r;
		}
		$list = $req->get_param('matches');
		if (!is_array($list) || !$list || count($list) > 500) {
			return onebet_err('Keine gültigen Spiele.');
		}
		$ids = array();
		foreach ($list as $m) {
			if (!is_array($m) || empty($m['home']) || empty($m['away']) || empty($m['ko'])) {
				continue;
			}
			$f = array('md' => $m['md'] ?? 1, 'ko' => $m['ko'], 'home' => $m['home'], 'away' => $m['away']);
			if (!empty($m['league'])) {
				$f['league'] = $m['league'];
			}
			$ids[] = onebet_match_save($r['id'], onebet_new_id(), $f);
		}
		return array('ids' => $ids);
	});

	// Spiel ändern (Ergebnis, Anstoß, Teams) / löschen
	$route('/rounds/' . $id . '/matches/(?P<mid>[A-Za-z0-9_-]{1,40})', 'PUT', function (WP_REST_Request $req) {
		$r = onebet_api_round($req['id'], true);
		if (is_wp_error($r)) {
			return $r;
		}
		if (!onebet_match_get($r['id'], $req['mid'])) {
			return onebet_err('Spiel nicht gefunden.', 404);
		}
		$f = array_intersect_key((array) $req->get_json_params(), array_flip(array('md', 'ko', 'home', 'away', 'hg', 'ag')));
		if (array_key_exists('hg', $f) && $f['hg'] !== null) {
			$f['live'] = null; // Endergebnis ersetzt den Live-Stand
		}
		onebet_match_save($r['id'], $req['mid'], $f);
		return array('ok' => true);
	});
	$route('/rounds/' . $id . '/matches/(?P<mid>[A-Za-z0-9_-]{1,40})', 'DELETE', function (WP_REST_Request $req) {
		$r = onebet_api_round($req['id'], true);
		if (is_wp_error($r)) {
			return $r;
		}
		onebet_match_delete($r['id'], $req['mid']);
		return array('ok' => true);
	});

	// Eigener Tipp: {h, a}; beide leer = Tipp löschen
	$route('/rounds/' . $id . '/tips/(?P<mid>[A-Za-z0-9_-]{1,40})', 'PUT', function (WP_REST_Request $req) {
		$r = onebet_api_round($req['id']);
		if (is_wp_error($r)) {
			return $r;
		}
		$uid = get_current_user_id();
		if (!onebet_is_member($r['id'], $uid)) {
			return onebet_err('Tritt zuerst der Tipprunde bei.', 403);
		}
		$m = onebet_match_get($r['id'], $req['mid']);
		if (!$m) {
			return onebet_err('Spiel nicht gefunden.', 404);
		}
		if ($m['kickoff'] <= onebet_now_dt()) {
			return onebet_err('Das Spiel hat schon begonnen.', 409);
		}
		$h = $req->get_param('h');
		$a = $req->get_param('a');
		if (($h === null || $h === '') && ($a === null || $a === '')) {
			onebet_tip_delete($r['id'], $m['id'], $uid);
		} elseif (is_numeric($h) && is_numeric($a)) {
			onebet_tip_save($r['id'], $m['id'], $uid, (int) $h, (int) $a);
		} else {
			return onebet_err('Bitte beide Tore angeben.');
		}
		return array('ok' => true);
	});

	// Bonusfrage anlegen
	$route('/rounds/' . $id . '/bonus', 'POST', function (WP_REST_Request $req) {
		$r = onebet_api_round($req['id'], true);
		if (is_wp_error($r)) {
			return $r;
		}
		$q = trim((string) $req->get_param('q'));
		if ($q === '' || !$req->get_param('deadline')) {
			return onebet_err('Bitte Frage und Frist angeben.');
		}
		$bid = onebet_bonus_save($r['id'], onebet_new_id(), array('question' => $q, 'points' => (int) $req->get_param('points'), 'deadline' => $req->get_param('deadline')));
		return array('id' => $bid);
	});

	// Bonusfrage: Lösung setzen (Spielleiter) / löschen / eigene Antwort
	$bonus_round = function ($bid, $manage) {
		$q = onebet_valid_id((string) $bid) ? onebet_bonus_get((string) $bid) : null;
		if (!$q) {
			return onebet_err('Bonusfrage nicht gefunden.', 404);
		}
		$r = onebet_api_round($q['round_id'], $manage);
		return is_wp_error($r) ? $r : array($q, $r);
	};
	$route('/bonus/' . $id, 'PUT', function (WP_REST_Request $req) use ($bonus_round) {
		$x = $bonus_round($req['id'], true);
		if (is_wp_error($x)) {
			return $x;
		}
		onebet_bonus_save($x[1]['id'], $x[0]['id'], array('answer' => (string) $req->get_param('answer')));
		return array('ok' => true);
	});
	$route('/bonus/' . $id, 'DELETE', function (WP_REST_Request $req) use ($bonus_round) {
		$x = $bonus_round($req['id'], true);
		if (is_wp_error($x)) {
			return $x;
		}
		onebet_bonus_delete($x[0]['id']);
		return array('ok' => true);
	});
	$route('/bonus/' . $id . '/answer', 'PUT', function (WP_REST_Request $req) use ($bonus_round) {
		$x = $bonus_round($req['id'], false);
		if (is_wp_error($x)) {
			return $x;
		}
		$uid = get_current_user_id();
		if (!onebet_is_member($x[1]['id'], $uid)) {
			return onebet_err('Tritt zuerst der Tipprunde bei.', 403);
		}
		if ($x[0]['deadline'] <= onebet_now_dt()) {
			return onebet_err('Die Antwortfrist ist abgelaufen.', 409);
		}
		onebet_answer_save($x[0]['id'], $uid, (string) $req->get_param('answer'));
		return array('ok' => true);
	});
});
