<?php
/**
 * Datenablage: eigene Tabellen in der WordPress-Datenbank (MySQL/MariaDB).
 *
 *   onebet_rounds         Tipprunden mit Punkteregeln
 *   onebet_matches        Spiele einer Runde (Schlüssel: round_id + id)
 *   onebet_members        Wer in welcher Runde mitspielt
 *   onebet_tips           Ein Tipp pro Spieler und Spiel
 *   onebet_bonus          Bonusfragen einer Runde
 *   onebet_bonus_answers  Antworten der Spieler auf Bonusfragen
 *
 * Zeiten liegen als UTC in DATETIME-Spalten; nach außen gibt das Plugin Millisekunden seit 1970 aus.
 */
if (!defined('ABSPATH')) {
	exit;
}

function onebet_t($name) {
	global $wpdb;
	return $wpdb->prefix . 'onebet_' . $name;
}

function onebet_ms_to_dt($ms) {
	return gmdate('Y-m-d H:i:s', (int) floor(((float) $ms) / 1000));
}

function onebet_dt_to_ms($dt) {
	return $dt ? strtotime($dt . ' UTC') * 1000 : null;
}

function onebet_now_dt() {
	return gmdate('Y-m-d H:i:s');
}

function onebet_new_id() {
	return strtolower(wp_generate_password(12, false, false));
}

function onebet_valid_id($id) {
	return is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id);
}

/* ---------- Schema ---------- */

function onebet_db_upgrade() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$c = $wpdb->get_charset_collate();

	dbDelta('CREATE TABLE ' . onebet_t('rounds') . " (
		id varchar(40) NOT NULL,
		name varchar(80) NOT NULL,
		league varchar(80) DEFAULT NULL,
		owner_id bigint(20) unsigned NOT NULL DEFAULT 0,
		score_exact tinyint(3) unsigned NOT NULL DEFAULT 4,
		score_diff tinyint(3) unsigned NOT NULL DEFAULT 3,
		score_tend tinyint(3) unsigned NOT NULL DEFAULT 2,
		created_at datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY owner_id (owner_id),
		KEY league (league)
	) $c;");

	dbDelta('CREATE TABLE ' . onebet_t('matches') . " (
		round_id varchar(40) NOT NULL,
		id varchar(40) NOT NULL,
		matchday smallint(5) unsigned NOT NULL DEFAULT 1,
		kickoff datetime NOT NULL,
		home varchar(60) NOT NULL,
		away varchar(60) NOT NULL,
		league varchar(80) DEFAULT NULL,
		home_goals tinyint(3) unsigned DEFAULT NULL,
		away_goals tinyint(3) unsigned DEFAULT NULL,
		live_home tinyint(3) unsigned DEFAULT NULL,
		live_away tinyint(3) unsigned DEFAULT NULL,
		odds_home decimal(6,2) DEFAULT NULL,
		odds_draw decimal(6,2) DEFAULT NULL,
		odds_away decimal(6,2) DEFAULT NULL,
		odds_count smallint(5) unsigned DEFAULT NULL,
		odds_updated datetime DEFAULT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (round_id,id),
		KEY round_matchday (round_id,matchday),
		KEY kickoff (kickoff)
	) $c;");

	dbDelta('CREATE TABLE ' . onebet_t('members') . " (
		round_id varchar(40) NOT NULL,
		user_id bigint(20) unsigned NOT NULL,
		joined_at datetime NOT NULL,
		PRIMARY KEY  (round_id,user_id),
		KEY user_id (user_id)
	) $c;");

	dbDelta('CREATE TABLE ' . onebet_t('tips') . " (
		round_id varchar(40) NOT NULL,
		match_id varchar(40) NOT NULL,
		user_id bigint(20) unsigned NOT NULL,
		home_goals tinyint(3) unsigned NOT NULL,
		away_goals tinyint(3) unsigned NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (round_id,match_id,user_id),
		KEY round_user (round_id,user_id)
	) $c;");

	dbDelta('CREATE TABLE ' . onebet_t('bonus') . " (
		id varchar(40) NOT NULL,
		round_id varchar(40) NOT NULL,
		question varchar(200) NOT NULL,
		points smallint(5) unsigned NOT NULL DEFAULT 0,
		deadline datetime NOT NULL,
		answer varchar(120) DEFAULT NULL,
		PRIMARY KEY  (id),
		KEY round_id (round_id)
	) $c;");

	dbDelta('CREATE TABLE ' . onebet_t('bonus_answers') . " (
		bonus_id varchar(40) NOT NULL,
		user_id bigint(20) unsigned NOT NULL,
		answer varchar(120) NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (bonus_id,user_id)
	) $c;");

	onebet_migrate_v1();

	// Wer eine Runde angelegt hat, spielt in ihr mit (betrifft u. a. vom Liga-Import angelegte Runden aus 1.x)
	$wpdb->query('INSERT IGNORE INTO ' . onebet_t('members') . ' (round_id, user_id, joined_at) SELECT id, owner_id, created_at FROM ' . onebet_t('rounds') . ' WHERE owner_id > 0');

	// Liga der Runden aus den Verknüpfungen des Liga-Imports übernehmen, Spiele ohne Liga erben die ihrer Runde
	$links = get_option('onebet_import_links');
	if (is_array($links)) {
		foreach ($links as $l) {
			if (!empty($l['round']) && !empty($l['title'])) {
				$wpdb->query($wpdb->prepare('UPDATE ' . onebet_t('rounds') . " SET league = %s WHERE id = %s AND (league IS NULL OR league = '')", mb_substr($l['title'], 0, 80), $l['round']));
			}
		}
	}
	// Liga einer Runde aus Spielen oder Rundennamen ableiten, wenn sie noch fehlt
	onebet_fill_leagues();
	$wpdb->query('UPDATE ' . onebet_t('matches') . ' m JOIN ' . onebet_t('rounds') . " r ON r.id = m.round_id SET m.league = r.league WHERE (m.league IS NULL OR m.league = '') AND r.league IS NOT NULL AND r.league <> ''");

	update_option('onebet_db_version', ONEBET_DB_VERSION);
}

/** Runden ohne Liga: häufigste Liga ihrer Spiele, sonst Rundenname ohne Saison (z. B. „1. Fußball-Bundesliga 2026/27“). */
function onebet_fill_leagues() {
	global $wpdb;
	$strip = function ($v) {
		return trim(preg_replace('#\s*\(?\d{4}(\s*[/-]\s*\d{2,4})?\)?\s*$#u', '', (string) $v));
	};
	$rows = $wpdb->get_results('SELECT id, name, league FROM ' . onebet_t('rounds'), ARRAY_A);
	$n    = 0;
	foreach ($rows as $r) {
		if ((string) $r['league'] !== '') {
			// Saison gehört nicht zur Liga: „2. Fußball-Bundesliga 2026/2027“ → „2. Fußball-Bundesliga“
			$clean = $strip($r['league']);
			if ($clean !== '' && $clean !== $r['league']) {
				$wpdb->update(onebet_t('rounds'), array('league' => $clean), array('id' => $r['id']));
				$wpdb->update(onebet_t('matches'), array('league' => $clean), array('round_id' => $r['id'], 'league' => $r['league']));
				$n++;
			}
			continue;
		}
		$lg = $wpdb->get_var($wpdb->prepare('SELECT league FROM ' . onebet_t('matches') . " WHERE round_id = %s AND league IS NOT NULL AND league <> '' GROUP BY league ORDER BY COUNT(*) DESC LIMIT 1", $r['id']));
		$lg = $strip($lg ?: $r['name']);
		if ($lg !== '') {
			$wpdb->update(onebet_t('rounds'), array('league' => mb_substr($lg, 0, 80)), array('id' => $r['id']));
			$n++;
		}
	}
	return $n;
}

function onebet_league_in($v) {
	$v = trim((string) $v);
	return $v === '' ? null : mb_substr($v, 0, 80);
}

/**
 * Übernimmt die Daten aus der Tabelle onebet_docs (Version 1.x, ein JSON-Dokument pro Runde, Spiel und Spieler).
 * Die alte Tabelle bleibt als Sicherung stehen; die Übernahme läuft nur einmal.
 */
function onebet_migrate_v1() {
	global $wpdb;
	$old = $wpdb->prefix . 'onebet_docs';
	if (get_option('onebet_migrated_v1') || $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $old)) !== $old) {
		return;
	}
	$rows = $wpdb->get_results("SELECT path, data FROM $old", ARRAY_A);
	$n    = array('rounds' => 0, 'matches' => 0, 'tips' => 0, 'bonus' => 0);
	// Zuerst Runden, damit Spiele und Tipps zugeordnet werden können
	usort($rows, function ($a, $b) {
		return substr_count($a['path'], '/') <=> substr_count($b['path'], '/');
	});
	foreach ($rows as $r) {
		$p = explode('/', $r['path']);
		$d = json_decode($r['data'], true);
		if (!is_array($d)) {
			continue;
		}
		if ($p[0] === 'rounds' && count($p) === 2 && onebet_valid_id($p[1])) {
			$s = isset($d['scoring']) && is_array($d['scoring']) ? $d['scoring'] : array();
			onebet_round_save($p[1], array(
				'name'     => (string) ($d['name'] ?? $p[1]),
				'owner_id' => (int) ($d['owner'] ?? 0),
				'scoring'  => $s,
				'created'  => $d['created'] ?? null,
			));
			foreach (($d['bonus'] ?? array()) as $q) {
				if (!empty($q['id']) && onebet_valid_id($q['id'])) {
					onebet_bonus_save($p[1], $q['id'], array(
						'question' => (string) ($q['q'] ?? ''),
						'points'   => (int) ($q['points'] ?? 0),
						'deadline' => $q['deadline'] ?? 0,
						'answer'   => (string) ($q['answer'] ?? ''),
					));
					$n['bonus']++;
				}
			}
			$n['rounds']++;
		} elseif ($p[0] === 'rounds' && count($p) === 4 && $p[2] === 'matches' && onebet_valid_id($p[3])) {
			onebet_doc_put($r['path'], $d);
			$n['matches']++;
		} elseif ($p[0] === 'tips' && count($p) === 2 && ctype_digit($p[1])) {
			$uid = (int) $p[1];
			foreach (($d['rounds'] ?? array()) as $rid => $rr) {
				if (!onebet_valid_id((string) $rid) || !onebet_round_get((string) $rid)) {
					continue;
				}
				onebet_member_add((string) $rid, $uid, $rr['joined'] ?? null);
				foreach (($rr['t'] ?? array()) as $mid => $t) {
					if (is_array($t) && isset($t[0], $t[1]) && onebet_valid_id((string) $mid)) {
						onebet_tip_save((string) $rid, (string) $mid, $uid, (int) $t[0], (int) $t[1]);
						$n['tips']++;
					}
				}
				foreach (($rr['b'] ?? array()) as $bid => $ans) {
					if (onebet_valid_id((string) $bid) && trim((string) $ans) !== '') {
						onebet_answer_save((string) $bid, $uid, (string) $ans);
					}
				}
			}
		}
	}
	update_option('onebet_migrated_v1', array('at' => time()) + $n, false);
}

/* ---------- Runden ---------- */

function onebet_round_get($id) {
	global $wpdb;
	$r = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . onebet_t('rounds') . ' WHERE id = %s', $id), ARRAY_A);
	return $r ?: null;
}

function onebet_rounds_all() {
	global $wpdb;
	return $wpdb->get_results('SELECT r.*, (SELECT COUNT(*) FROM ' . onebet_t('members') . ' m WHERE m.round_id = r.id) AS member_count FROM ' . onebet_t('rounds') . ' r ORDER BY r.created_at, r.name', ARRAY_A);
}

/** Legt eine Runde an oder ändert sie. $f: name, owner_id, scoring (e,d,t), created (ms). */
function onebet_round_save($id, $f) {
	global $wpdb;
	$old = onebet_round_get($id);
	$s   = isset($f['scoring']) && is_array($f['scoring']) ? $f['scoring'] : array();
	$row = array(
		'id'          => $id,
		'name'        => mb_substr(trim((string) ($f['name'] ?? ($old['name'] ?? ''))), 0, 80),
		'league'      => array_key_exists('league', $f) ? onebet_league_in($f['league']) : ($old['league'] ?? null),
		'owner_id'    => (int) ($old ? $old['owner_id'] : ($f['owner_id'] ?? 0)),
		'score_exact' => max(0, min(50, (int) ($s['e'] ?? ($old['score_exact'] ?? 4)))),
		'score_diff'  => max(0, min(50, (int) ($s['d'] ?? ($old['score_diff'] ?? 3)))),
		'score_tend'  => max(0, min(50, (int) ($s['t'] ?? ($old['score_tend'] ?? 2)))),
		'created_at'  => $old ? $old['created_at'] : (!empty($f['created']) ? onebet_ms_to_dt($f['created']) : onebet_now_dt()),
	);
	$wpdb->replace(onebet_t('rounds'), $row);
	return $id;
}

function onebet_round_delete($id) {
	global $wpdb;
	$bonus = $wpdb->get_col($wpdb->prepare('SELECT id FROM ' . onebet_t('bonus') . ' WHERE round_id = %s', $id));
	foreach ($bonus as $bid) {
		$wpdb->delete(onebet_t('bonus_answers'), array('bonus_id' => $bid));
	}
	foreach (array('bonus', 'tips', 'members', 'matches') as $t) {
		$wpdb->delete(onebet_t($t), array('round_id' => $id));
	}
	$wpdb->delete(onebet_t('rounds'), array('id' => $id));
}

/* ---------- Spiele ---------- */

function onebet_match_get($round_id, $id) {
	global $wpdb;
	$r = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . onebet_t('matches') . ' WHERE round_id = %s AND id = %s', $round_id, $id), ARRAY_A);
	return $r ?: null;
}

function onebet_matches($round_id) {
	global $wpdb;
	return $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . onebet_t('matches') . ' WHERE round_id = %s ORDER BY matchday, kickoff, home', $round_id), ARRAY_A);
}

/**
 * Legt ein Spiel an oder ändert es. Nur übergebene Felder werden geändert.
 * $f: md, ko (ms), home, away, hg, ag, live (array h,a oder null), odds (array h,d,a,n,t oder null).
 */
function onebet_match_save($round_id, $id, $f) {
	global $wpdb;
	$old = onebet_match_get($round_id, $id);
	$row = $old ?: array(
		'round_id' => $round_id, 'id' => $id, 'matchday' => 1, 'kickoff' => onebet_now_dt(), 'home' => '', 'away' => '', 'league' => null,
		'home_goals' => null, 'away_goals' => null, 'live_home' => null, 'live_away' => null,
		'odds_home' => null, 'odds_draw' => null, 'odds_away' => null, 'odds_count' => null, 'odds_updated' => null,
	);
	$goal = function ($v) {
		return $v === null || $v === '' ? null : max(0, min(99, (int) $v));
	};
	if (array_key_exists('md', $f)) {
		$row['matchday'] = max(1, min(999, (int) $f['md']));
	}
	if (array_key_exists('ko', $f)) {
		$row['kickoff'] = onebet_ms_to_dt($f['ko']);
	}
	foreach (array('home', 'away') as $k) {
		if (array_key_exists($k, $f)) {
			$row[$k] = mb_substr(trim((string) $f[$k]), 0, 60);
		}
	}
	if (array_key_exists('league', $f)) {
		$row['league'] = onebet_league_in($f['league']);
	} elseif (!$old) {
		$r             = onebet_round_get($round_id);
		$row['league'] = $r ? $r['league'] : null;
	}
	if (array_key_exists('hg', $f) || array_key_exists('ag', $f)) {
		$row['home_goals'] = $goal($f['hg'] ?? null);
		$row['away_goals'] = $goal($f['ag'] ?? null);
		if ($row['home_goals'] === null || $row['away_goals'] === null) {
			$row['home_goals'] = $row['away_goals'] = null;
		}
	}
	if (array_key_exists('live', $f)) {
		$l                = is_array($f['live']) ? $f['live'] : null;
		$row['live_home'] = $l ? $goal($l['h'] ?? null) : null;
		$row['live_away'] = $l ? $goal($l['a'] ?? null) : null;
	}
	if (array_key_exists('odds', $f)) {
		$o                   = is_array($f['odds']) ? $f['odds'] : null;
		$row['odds_home']    = $o ? round((float) $o['h'], 2) : null;
		$row['odds_draw']    = $o ? round((float) $o['d'], 2) : null;
		$row['odds_away']    = $o ? round((float) $o['a'], 2) : null;
		$row['odds_count']   = $o && isset($o['n']) ? (int) $o['n'] : null;
		$row['odds_updated'] = $o ? onebet_ms_to_dt($o['t'] ?? time() * 1000) : null;
	}
	$row['updated_at'] = onebet_now_dt();
	unset($row['member_count']);
	$wpdb->replace(onebet_t('matches'), $row);
	return $id;
}

function onebet_match_delete($round_id, $id) {
	global $wpdb;
	$wpdb->delete(onebet_t('tips'), array('round_id' => $round_id, 'match_id' => $id));
	$wpdb->delete(onebet_t('matches'), array('round_id' => $round_id, 'id' => $id));
}

/** Ein Spiel als Dokument im Format der App (md, ko, home, away, hg, ag, live, odds). */
function onebet_match_doc($m) {
	$d = array(
		'md'   => (int) $m['matchday'],
		'ko'   => onebet_dt_to_ms($m['kickoff']),
		'home' => $m['home'],
		'away' => $m['away'],
		'league' => (string) $m['league'],
		'hg'   => $m['home_goals'] === null ? null : (int) $m['home_goals'],
		'ag'   => $m['away_goals'] === null ? null : (int) $m['away_goals'],
	);
	if ($m['live_home'] !== null && $m['live_away'] !== null) {
		$d['live'] = array('h' => (int) $m['live_home'], 'a' => (int) $m['live_away']);
	}
	if ($m['odds_home'] !== null) {
		$d['odds'] = array(
			'h' => (float) $m['odds_home'],
			'd' => (float) $m['odds_draw'],
			'a' => (float) $m['odds_away'],
			'n' => $m['odds_count'] === null ? null : (int) $m['odds_count'],
			't' => onebet_dt_to_ms($m['odds_updated']),
		);
	}
	return $d;
}

/* ---------- Mitglieder, Tipps, Bonusfragen ---------- */

function onebet_is_member($round_id, $user_id) {
	global $wpdb;
	return (bool) $wpdb->get_var($wpdb->prepare('SELECT 1 FROM ' . onebet_t('members') . ' WHERE round_id = %s AND user_id = %d', $round_id, $user_id));
}

function onebet_member_add($round_id, $user_id, $joined_ms = null) {
	global $wpdb;
	if (onebet_is_member($round_id, $user_id)) {
		return;
	}
	$wpdb->insert(onebet_t('members'), array(
		'round_id'  => $round_id,
		'user_id'   => $user_id,
		'joined_at' => $joined_ms ? onebet_ms_to_dt($joined_ms) : onebet_now_dt(),
	), array('%s', '%d', '%s'));
}

function onebet_tip_save($round_id, $match_id, $user_id, $h, $a) {
	global $wpdb;
	$wpdb->replace(onebet_t('tips'), array(
		'round_id'   => $round_id,
		'match_id'   => $match_id,
		'user_id'    => $user_id,
		'home_goals' => max(0, min(99, (int) $h)),
		'away_goals' => max(0, min(99, (int) $a)),
		'updated_at' => onebet_now_dt(),
	), array('%s', '%s', '%d', '%d', '%d', '%s'));
}

function onebet_tip_delete($round_id, $match_id, $user_id) {
	global $wpdb;
	$wpdb->delete(onebet_t('tips'), array('round_id' => $round_id, 'match_id' => $match_id, 'user_id' => $user_id), array('%s', '%s', '%d'));
}

function onebet_bonus_get($id) {
	global $wpdb;
	$r = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . onebet_t('bonus') . ' WHERE id = %s', $id), ARRAY_A);
	return $r ?: null;
}

/** $f: question, points, deadline (ms), answer */
function onebet_bonus_save($round_id, $id, $f) {
	global $wpdb;
	$old = onebet_bonus_get($id);
	$wpdb->replace(onebet_t('bonus'), array(
		'id'       => $id,
		'round_id' => $round_id,
		'question' => mb_substr(trim((string) ($f['question'] ?? ($old['question'] ?? ''))), 0, 200),
		'points'   => max(0, min(999, (int) ($f['points'] ?? ($old['points'] ?? 0)))),
		'deadline' => array_key_exists('deadline', $f) ? onebet_ms_to_dt($f['deadline']) : ($old['deadline'] ?? onebet_now_dt()),
		'answer'   => array_key_exists('answer', $f) ? (trim((string) $f['answer']) === '' ? null : mb_substr(trim((string) $f['answer']), 0, 120)) : ($old['answer'] ?? null),
	));
	return $id;
}

function onebet_bonus_delete($id) {
	global $wpdb;
	$wpdb->delete(onebet_t('bonus_answers'), array('bonus_id' => $id));
	$wpdb->delete(onebet_t('bonus'), array('id' => $id));
}

function onebet_answer_save($bonus_id, $user_id, $answer) {
	global $wpdb;
	$answer = mb_substr(trim((string) $answer), 0, 120);
	if ($answer === '') {
		$wpdb->delete(onebet_t('bonus_answers'), array('bonus_id' => $bonus_id, 'user_id' => $user_id), array('%s', '%d'));
		return;
	}
	$wpdb->replace(onebet_t('bonus_answers'), array(
		'bonus_id'   => $bonus_id,
		'user_id'    => $user_id,
		'answer'     => $answer,
		'updated_at' => onebet_now_dt(),
	), array('%s', '%d', '%s', '%s'));
}

/* ---------- Kompatibilität: Dokument-Zugriff wie in Version 1.x (für den Liga-Import) ---------- */

/** Runde ('rounds/<id>') oder Spiel ('rounds/<id>/matches/<mid>') als Dokument, sonst null. */
function onebet_doc_get($path) {
	$p = explode('/', (string) $path);
	if ($p[0] === 'rounds' && count($p) === 2) {
		$r = onebet_round_get($p[1]);
		return $r ? array(
			'name'    => $r['name'],
			'league'  => (string) $r['league'],
			'owner'   => (string) $r['owner_id'],
			'created' => onebet_dt_to_ms($r['created_at']),
			'scoring' => array('e' => (int) $r['score_exact'], 'd' => (int) $r['score_diff'], 't' => (int) $r['score_tend']),
		) : null;
	}
	if ($p[0] === 'rounds' && count($p) === 4 && $p[2] === 'matches') {
		$m = onebet_match_get($p[1], $p[3]);
		return $m ? onebet_match_doc($m) : null;
	}
	return null;
}

/** Alle Runden ('rounds') oder alle Spiele einer Runde ('rounds/<id>/matches') als id => Dokument. */
function onebet_doc_children($parent) {
	$p   = explode('/', (string) $parent);
	$out = array();
	if ($parent === 'rounds') {
		foreach (onebet_rounds_all() as $r) {
			$out[$r['id']] = onebet_doc_get('rounds/' . $r['id']);
		}
	} elseif ($p[0] === 'rounds' && count($p) === 3 && $p[2] === 'matches') {
		foreach (onebet_matches($p[1]) as $m) {
			$out[$m['id']] = onebet_match_doc($m);
		}
	}
	return $out;
}

/** Schreibt eine Runde oder ein Spiel im Dokumentformat. Bei Spielen fehlen live/odds im Dokument = löschen. */
function onebet_doc_put($path, $doc) {
	$p   = explode('/', (string) $path);
	$doc = (array) $doc;
	if ($p[0] === 'rounds' && count($p) === 2 && onebet_valid_id($p[1])) {
		$f = array(
			'name'     => $doc['name'] ?? '',
			'owner_id' => (int) ($doc['owner'] ?? 0),
			'scoring'  => isset($doc['scoring']) ? (array) $doc['scoring'] : array(),
			'created'  => $doc['created'] ?? null,
		);
		if (array_key_exists('league', $doc)) {
			$f['league'] = $doc['league'];
		}
		return onebet_round_save($p[1], $f);
	}
	if ($p[0] === 'rounds' && count($p) === 4 && $p[2] === 'matches' && onebet_valid_id($p[3]) && onebet_round_get($p[1])) {
		$f = array(
			'md'   => $doc['md'] ?? 1,
			'ko'   => $doc['ko'] ?? time() * 1000,
			'home' => $doc['home'] ?? '',
			'away' => $doc['away'] ?? '',
			'hg'   => $doc['hg'] ?? null,
			'ag'   => $doc['ag'] ?? null,
			'live' => isset($doc['live']) ? (array) $doc['live'] : null,
			'odds' => isset($doc['odds']) ? (array) $doc['odds'] : null,
		);
		if (array_key_exists('league', $doc)) {
			$f['league'] = $doc['league'];
		}
		return onebet_match_save($p[1], $p[3], $f);
	}
	return false;
}

/** Alter Name aus Version 1.x */
function onebet_get($path) {
	return onebet_doc_get($path);
}
