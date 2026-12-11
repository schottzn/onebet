<?php
/**
 * Plugin Name: onebet Liga-Import
 * Description: Importiert Fußball-Ligen mit allen Spielen in eine onebet-Tipprunde und trägt Ergebnisse und Anstoßzeiten automatisch nach. Quellen: OpenLigaDB (kostenlos, ohne Schlüssel), optional football-data.org; Quoten optional über The Odds API. Braucht das Plugin „onebet Tipprunde“.
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * Text Domain: onebet-import
 */

if (!defined('ABSPATH')) {
	exit;
}

define('ONEBET_IMPORT_VERSION', '1.0.0');
define('ONEBET_IMPORT_LINKS', 'onebet_import_links');
define('ONEBET_IMPORT_KEY', 'onebet_import_fd_key');
define('ONEBET_IMPORT_CRON', 'onebet_import_sync');
define('ONEBET_IMPORT_ODDS_KEY', 'onebet_import_odds_key');

/* ---------- Quellen ---------- */

/** Bekannte Wettbewerbe als Vorschlag, falls die Ligaliste von OpenLigaDB nicht geladen werden kann. */
function onebet_import_presets() {
	return array(
		'openligadb' => array(
			'bl1'      => '1. Fußball-Bundesliga',
			'bl2'      => '2. Fußball-Bundesliga',
			'bl3'      => '3. Liga',
			'dfb'      => 'DFB-Pokal',
		),
		'footballdata' => array(
			'BL1' => 'Bundesliga',
			'PL'  => 'Premier League (England)',
			'PD'  => 'La Liga (Spanien)',
			'SA'  => 'Serie A (Italien)',
			'FL1' => 'Ligue 1 (Frankreich)',
			'DED' => 'Eredivisie (Niederlande)',
			'PPL' => 'Primeira Liga (Portugal)',
			'ELC' => 'Championship (England)',
			'BSA' => 'Série A (Brasilien)',
			'CL'  => 'Champions League',
			'EC'  => 'Europameisterschaft',
			'WC'  => 'Weltmeisterschaft',
		),
	);
}

function onebet_import_source_label($source) {
	return $source === 'footballdata' ? 'football-data.org' : 'OpenLigaDB';
}

/** Saison, die gerade läuft: ab Juli die neue (2026 = Saison 2026/27). */
function onebet_import_current_season() {
	$y = (int) current_time('Y');
	return (int) current_time('n') >= 7 ? $y : $y - 1;
}

function onebet_import_http_json($url, $headers = array()) {
	$res = wp_remote_get($url, array('timeout' => 25, 'headers' => array_merge(array('Accept' => 'application/json'), $headers)));
	if (is_wp_error($res)) {
		return $res;
	}
	$code = wp_remote_retrieve_response_code($res);
	$body = json_decode(wp_remote_retrieve_body($res), true);
	if ($code !== 200) {
		$msg = is_array($body) && isset($body['message']) ? $body['message'] : 'HTTP ' . $code;
		return new WP_Error('onebet_import_http', $msg);
	}
	if (!is_array($body)) {
		return new WP_Error('onebet_import_json', 'Antwort war kein JSON');
	}
	return $body;
}

/** Alle Fußball-Wettbewerbe von OpenLigaDB (einen Tag zwischengespeichert). */
function onebet_import_openligadb_leagues($force = false) {
	$cached = get_transient('onebet_import_oldb_leagues');
	if (!$force && is_array($cached)) {
		return $cached;
	}
	$data = onebet_import_http_json('https://api.openligadb.de/getavailableleagues');
	if (is_wp_error($data)) {
		return $data;
	}
	$out = array();
	foreach ($data as $l) {
		$sport = isset($l['sport']) && is_array($l['sport']) ? $l['sport'] : array();
		$sid   = isset($sport['sportId']) ? (int) $sport['sportId'] : 0;
		$sname = isset($sport['sportName']) ? strtolower($sport['sportName']) : '';
		if ($sid !== 1 && strpos($sname, 'fußball') === false && strpos($sname, 'fussball') === false && strpos($sname, 'football') === false) {
			continue;
		}
		if (empty($l['leagueShortcut']) || empty($l['leagueSeason'])) {
			continue;
		}
		$out[] = array(
			'shortcut' => (string) $l['leagueShortcut'],
			'season'   => (int) $l['leagueSeason'],
			'name'     => (string) ($l['leagueName'] ?? $l['leagueShortcut']),
		);
	}
	usort($out, function ($a, $b) {
		return $b['season'] - $a['season'] ?: strcasecmp($a['name'], $b['name']);
	});
	set_transient('onebet_import_oldb_leagues', $out, DAY_IN_SECONDS);
	return $out;
}

/**
 * Lädt alle Spiele eines Wettbewerbs als einheitliche Liste:
 * [ext, md, ko (ms), home, away, hg, ag, league_name]
 */
function onebet_import_fetch($source, $league, $season) {
	return $source === 'footballdata'
		? onebet_import_fetch_footballdata($league, $season)
		: onebet_import_fetch_openligadb($league, $season);
}

/**
 * Ergebnis nach 90 Minuten aus matchResults. Verlässlich ist resultTypeKind „After90Minutes“;
 * ältere Antworten ohne resultTypeKind haben das Endergebnis unter resultTypeID 2.
 */
function onebet_import_oldb_90($results) {
	$legacy = null;
	foreach ((array) $results as $r) {
		$kind = isset($r['resultTypeKind']) ? (string) $r['resultTypeKind'] : '';
		if ($kind === 'After90Minutes') {
			return $r;
		}
		if ($kind === '' && (int) ($r['resultTypeID'] ?? 0) === 2) {
			$legacy = $r;
		}
	}
	return $legacy;
}

/** Ein Spiel von OpenLigaDB in das einheitliche Format bringen (ohne Spieltag-Nummer). */
function onebet_import_oldb_row($m, $league = '') {
	$g = isset($m['group']) && is_array($m['group']) ? $m['group'] : array();
	// OpenLigaDB schreibt das Feld je nach Version unterschiedlich
	$order = (int) ($g['groupOrderID'] ?? $g['groupOderID'] ?? 0);
	$utc   = $m['matchDateTimeUTC'] ?? '';
	$ts    = $utc ? strtotime($utc) : false;
	if (!$ts && !empty($m['matchDateTime'])) {
		$ts = strtotime($m['matchDateTime'] . ' Europe/Berlin');
	}
	$hg = $ag = $live = null;
	$r90 = onebet_import_oldb_90($m['matchResults'] ?? array());
	if (!empty($m['matchIsFinished'])) {
		if ($r90) {
			$hg = (int) $r90['pointsTeam1'];
			$ag = (int) $r90['pointsTeam2'];
		}
	} elseif ($ts && $ts <= time()) {
		// Läuft: Zwischenstand aus dem letzten Tor
		$live  = array('h' => 0, 'a' => 0);
		$goals = $m['goals'] ?? array();
		usort($goals, function ($x, $y) {
			return ((int) ($x['scoreTeam1'] ?? 0) + (int) ($x['scoreTeam2'] ?? 0)) <=> ((int) ($y['scoreTeam1'] ?? 0) + (int) ($y['scoreTeam2'] ?? 0));
		});
		if ($goals) {
			$last = end($goals);
			$live = array('h' => (int) $last['scoreTeam1'], 'a' => (int) $last['scoreTeam2']);
		}
		// Manche Spiele haben einen fortlaufend gepflegten Ergebnis-Eintrag
		if ($r90 && (int) $r90['pointsTeam1'] + (int) $r90['pointsTeam2'] > $live['h'] + $live['a']) {
			$live = array('h' => (int) $r90['pointsTeam1'], 'a' => (int) $r90['pointsTeam2']);
		}
	}
	return array(
		'ext'    => 'ol-' . (int) $m['matchID'],
		'order'  => $order,
		'md'     => null,
		'ko'     => $ts ? $ts * 1000 : 0,
		'home'   => (string) ($m['team1']['teamName'] ?? '?'),
		'away'   => (string) ($m['team2']['teamName'] ?? '?'),
		'hg'     => $hg,
		'ag'     => $ag,
		'live'   => $live,
		'league' => (string) ($m['leagueName'] ?? $league),
	);
}

function onebet_import_fetch_openligadb($league, $season) {
	$url  = 'https://api.openligadb.de/getmatchdata/' . rawurlencode($league) . '/' . (int) $season;
	$data = onebet_import_http_json($url);
	if (is_wp_error($data)) {
		return $data;
	}
	if (!$data) {
		return new WP_Error('onebet_import_empty', 'OpenLigaDB kennt für „' . $league . '“ in der Saison ' . $season . ' keine Spiele.');
	}
	$out    = array();
	$groups = array();
	foreach ($data as $m) {
		$row            = onebet_import_oldb_row($m, $league);
		$groups[$row['order']] = true;
		$out[]          = $row;
	}
	// Spieltage fortlaufend ab 1 nummerieren (Pokal-Runden haben teils große Lücken)
	$orders = array_keys($groups);
	sort($orders);
	$map = array_flip($orders);
	foreach ($out as &$o) {
		$o['md'] = $map[$o['order']] + 1;
		unset($o['order']);
	}
	return $out;
}

function onebet_import_fetch_footballdata($league, $season, $live = false) {
	$key = trim((string) get_option(ONEBET_IMPORT_KEY, ''));
	if ($key === '') {
		return new WP_Error('onebet_import_key', 'Für football-data.org fehlt der API-Schlüssel (Einstellungen auf der Import-Seite).');
	}
	$url  = 'https://api.football-data.org/v4/competitions/' . rawurlencode(strtoupper($league)) . '/matches?season=' . (int) $season;
	if ($live) {
		// Live: nur Spiele von gestern bis heute, eine Abfrage für die ganze Liga
		$url .= '&dateFrom=' . gmdate('Y-m-d', time() - DAY_IN_SECONDS) . '&dateTo=' . gmdate('Y-m-d', time() + DAY_IN_SECONDS);
	}
	$data = onebet_import_http_json($url, array('X-Auth-Token' => $key));
	if (is_wp_error($data)) {
		return $data;
	}
	if (empty($data['matches']) && $live) {
		return array();
	}
	if (empty($data['matches'])) {
		return new WP_Error('onebet_import_empty', 'football-data.org liefert für „' . $league . '“ ' . $season . ' keine Spiele.');
	}
	$stages = array();
	$rows   = array();
	foreach ($data['matches'] as $m) {
		$stage = (string) ($m['stage'] ?? '');
		if (!isset($stages[$stage])) {
			$stages[$stage] = count($stages);
		}
		$score = isset($m['score']) && is_array($m['score']) ? $m['score'] : array();
		// Getippt wird nach 90 Minuten: bei Verlängerung steht das in regularTime
		$res = !empty($score['regularTime']) && isset($score['regularTime']['home']) ? $score['regularTime'] : ($score['fullTime'] ?? array());
		$st     = $m['status'] ?? '';
		$fin    = $st === 'FINISHED' || $st === 'AWARDED';
		$inplay = $st === 'IN_PLAY' || $st === 'PAUSED' || $st === 'LIVE';
		$rows[] = array(
			'live'    => $inplay ? array('h' => (int) ($score['fullTime']['home'] ?? 0), 'a' => (int) ($score['fullTime']['away'] ?? 0)) : null,
			'ext'     => 'fd-' . (int) $m['id'],
			'matchday' => isset($m['matchday']) ? (int) $m['matchday'] : 0,
			'stage'   => $stage,
			'ko'      => !empty($m['utcDate']) ? strtotime($m['utcDate']) * 1000 : 0,
			'home'    => (string) ($m['homeTeam']['shortName'] ?? $m['homeTeam']['name'] ?? '') ?: 'offen',
			'away'    => (string) ($m['awayTeam']['shortName'] ?? $m['awayTeam']['name'] ?? '') ?: 'offen',
			'hg'      => $fin && isset($res['home']) ? (int) $res['home'] : null,
			'ag'      => $fin && isset($res['away']) ? (int) $res['away'] : null,
			'league'  => (string) ($data['competition']['name'] ?? $league),
		);
	}
	if ($live) {
		foreach ($rows as &$r) {
			$r['md'] = null; // Spieltag bleibt, wie er beim Import vergeben wurde
			unset($r['matchday'], $r['stage']);
		}
		return $rows;
	}
	// Liga: Spieltag aus der Quelle. Turnier: Gruppenspieltage, danach je K.-o.-Runde ein eigener Spieltag.
	$maxMd = 0;
	foreach ($rows as $r) {
		if ($r['stage'] === 'REGULAR_SEASON' || $r['stage'] === 'GROUP_STAGE' || $r['stage'] === 'LEAGUE_STAGE') {
			$maxMd = max($maxMd, $r['matchday']);
		}
	}
	$ko_stages = array();
	foreach ($rows as &$r) {
		if ($r['matchday'] > 0 && ($r['stage'] === 'REGULAR_SEASON' || $r['stage'] === 'GROUP_STAGE' || $r['stage'] === 'LEAGUE_STAGE' || $r['stage'] === '')) {
			$r['md'] = $r['matchday'];
		} else {
			if (!isset($ko_stages[$r['stage']])) {
				$ko_stages[$r['stage']] = $stages[$r['stage']];
			}
			$r['md'] = 0;
		}
	}
	unset($r);
	asort($ko_stages);
	$n = $maxMd;
	foreach ($ko_stages as $s => $_) {
		$ko_stages[$s] = ++$n;
	}
	foreach ($rows as &$r) {
		if (!$r['md']) {
			$r['md'] = $ko_stages[$r['stage']];
		}
		unset($r['matchday'], $r['stage']);
	}
	unset($r);
	return $rows;
}

/* ---------- Schreiben in onebet ---------- */

function onebet_import_ready() {
	return function_exists('onebet_table') && function_exists('onebet_get');
}

function onebet_import_put($path, $data) {
	global $wpdb;
	$wpdb->replace(onebet_table(), array(
		'path'    => $path,
		'parent'  => substr($path, 0, strrpos($path, '/')),
		'data'    => wp_json_encode((object) $data),
		'updated' => time(),
	), array('%s', '%s', '%s', '%d'));
}

/** Legt eine neue Tipprunde an und gibt ihre ID zurück. */
function onebet_import_create_round($name, $owner) {
	$id = strtolower(wp_generate_password(12, false, false));
	onebet_import_put('rounds/' . $id, array(
		'name'    => mb_substr($name, 0, 80),
		'owner'   => (string) $owner,
		'created' => time() * 1000,
		'scoring' => array('e' => 4, 'd' => 3, 't' => 2),
		'bonus'   => array(),
	));
	return $id;
}

/** Alle Tipprunden: id => Name */
function onebet_import_rounds() {
	global $wpdb;
	$out = array();
	if (!onebet_import_ready()) {
		return $out;
	}
	foreach ($wpdb->get_results($wpdb->prepare('SELECT path, data FROM ' . onebet_table() . ' WHERE parent = %s', 'rounds')) as $r) {
		$d = json_decode($r->data, true);
		$out[substr($r->path, 7)] = isset($d['name']) ? $d['name'] : substr($r->path, 7);
	}
	asort($out);
	return $out;
}

/**
 * Gleicht die Spiele einer Tipprunde mit der Quelle ab.
 * Neue Spiele werden angelegt; bei vorhandenen werden Anstoß, Spieltag, Teams und Ergebnis aktualisiert.
 * Von Hand eingetragene Ergebnisse bleiben stehen, solange die Quelle noch keins hat.
 */
function onebet_import_apply($round, $matches) {
	global $wpdb;
	$prefix = 'rounds/' . $round . '/matches';
	$have   = array();
	foreach ($wpdb->get_results($wpdb->prepare('SELECT path, data FROM ' . onebet_table() . ' WHERE parent = %s', $prefix)) as $r) {
		$have[substr($r->path, strlen($prefix) + 1)] = json_decode($r->data, true);
	}
	$stats = array('new' => 0, 'upd' => 0, 'res' => 0);
	foreach ($matches as $m) {
		if (!$m['ko']) {
			continue;
		}
		$id  = $m['ext'];
		$old = isset($have[$id]) ? $have[$id] : null;
		$doc = $old ?: array();
		if ($m['md'] === null && $old === null) {
			continue; // Live-Abfrage kennt nur schon importierte Spiele
		}
		$doc['md']   = $m['md'] !== null ? (int) $m['md'] : $old['md'];
		$doc['ko']   = (int) $m['ko'];
		$doc['home'] = mb_substr($m['home'], 0, 40);
		$doc['away'] = mb_substr($m['away'], 0, 40);
		if ($m['hg'] !== null && $m['ag'] !== null) {
			$doc['hg'] = $m['hg'];
			$doc['ag'] = $m['ag'];
			unset($doc['live']);
		} else {
			$doc['hg'] = isset($doc['hg']) ? $doc['hg'] : null;
			$doc['ag'] = isset($doc['ag']) ? $doc['ag'] : null;
			if (!empty($m['live']) && $doc['hg'] === null) {
				$doc['live'] = $m['live']; // Zwischenstand, zählt nicht für Punkte
			} elseif (isset($doc['live']) && (int) $m['ko'] > time() * 1000) {
				unset($doc['live']); // Spiel verlegt
			}
		}
		if ($old === $doc) {
			continue;
		}
		if ($old === null) {
			$stats['new']++;
		} elseif ($doc['hg'] !== ($old['hg'] ?? null) || $doc['ag'] !== ($old['ag'] ?? null) || ($doc['live'] ?? null) !== ($old['live'] ?? null)) {
			$stats['res']++;
		} else {
			$stats['upd']++;
		}
		onebet_import_put($prefix . '/' . $id, $doc);
	}
	return $stats;
}

/* ---------- Quoten (The Odds API) ---------- */

/** Passender Sport-Key bei The Odds API zu einem Liga-Kürzel. */
function onebet_import_guess_odds_sport($source, $league) {
	$l   = strtolower($league);
	$map = array(
		'bl1' => 'soccer_germany_bundesliga', 'bl2' => 'soccer_germany_bundesliga2', 'bl3' => 'soccer_germany_liga3',
		'dfb' => 'soccer_germany_dfb_pokal', 'pl' => 'soccer_epl', 'pd' => 'soccer_spain_la_liga', 'sa' => 'soccer_italy_serie_a',
		'fl1' => 'soccer_france_ligue_one', 'ded' => 'soccer_netherlands_eredivisie', 'ppl' => 'soccer_portugal_primeira_liga',
		'elc' => 'soccer_efl_champ', 'bsa' => 'soccer_brazil_campeonato', 'cl' => 'soccer_uefa_champs_league',
		'ec' => 'soccer_uefa_european_championship', 'wc' => 'soccer_fifa_world_cup',
	);
	if (isset($map[$l])) {
		return $map[$l];
	}
	if (preg_match('/^(wm|wc)\d*$/', $l)) {
		return 'soccer_fifa_world_cup';
	}
	if (preg_match('/^(em|euro)\d*$/', $l)) {
		return 'soccer_uefa_european_championship';
	}
	if (preg_match('/^(cl|ucl)\d*$/', $l)) {
		return 'soccer_uefa_champs_league';
	}
	return '';
}

function onebet_import_norm_team($name) {
	$s = strtr(mb_strtolower($name), array('ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'á' => 'a', 'í' => 'i', 'ó' => 'o', 'ñ' => 'n', 'ç' => 'c', 'ø' => 'o'));
	$s = function_exists('remove_accents') ? remove_accents($s) : $s;
	$s = preg_replace('/[^a-z0-9 ]+/', ' ', $s);
	$stop = array('fc', 'sc', 'sv', 'vfl', 'vfb', 'tsg', 'fsv', 'bsc', 'ssv', 'ac', 'cf', 'afc', 'club', 'de', 'the', 'tsv', 'spvgg', 'sk', 'fk', 'ss', 'as', 'rc', 'cd', 'ud', 'us', '1', '04', '05', '09', '1846', '1899', '1900', '1910');
	return array_values(array_diff(array_filter(explode(' ', $s)), $stop));
}

/** Ähnlichkeit zweier Mannschaftsnamen, 0 bis 1. */
function onebet_import_team_score($a, $b) {
	$ta = onebet_import_norm_team($a);
	$tb = onebet_import_norm_team($b);
	if (!$ta || !$tb) {
		return 0;
	}
	$hit = 0;
	foreach ($ta as $x) {
		foreach ($tb as $y) {
			$n = min(strlen($x), strlen($y));
			if ($x === $y || ($n >= 4 && strncmp($x, $y, $n) === 0) || ($n >= 5 && levenshtein($x, $y) <= 2)) {
				$hit++;
				break;
			}
		}
	}
	similar_text(implode(' ', $ta), implode(' ', $tb), $pct);
	return max($hit / min(count($ta), count($tb)), $pct / 100);
}

/**
 * Holt die Quoten eines Wettbewerbs und schreibt sie in die noch nicht angepfiffenen Spiele der Runde.
 * Zuordnung über Anstoßzeit (±90 Minuten) und Ähnlichkeit der Mannschaftsnamen.
 */
function onebet_import_odds($round, $sport) {
	global $wpdb;
	$key = trim((string) get_option(ONEBET_IMPORT_ODDS_KEY, ''));
	if ($key === '' || $sport === '') {
		return new WP_Error('onebet_import_odds', $key === '' ? 'Kein Odds-API-Schlüssel eingetragen.' : 'Kein Quoten-Wettbewerb festgelegt.');
	}
	$url = add_query_arg(array('apiKey' => $key, 'regions' => 'eu', 'markets' => 'h2h', 'oddsFormat' => 'decimal'), 'https://api.the-odds-api.com/v4/sports/' . rawurlencode($sport) . '/odds/');
	$res = wp_remote_get($url, array('timeout' => 25));
	if (is_wp_error($res)) {
		return $res;
	}
	update_option('onebet_import_odds_left', wp_remote_retrieve_header($res, 'x-requests-remaining'), false);
	$events = json_decode(wp_remote_retrieve_body($res), true);
	if (wp_remote_retrieve_response_code($res) !== 200 || !is_array($events)) {
		return new WP_Error('onebet_import_odds', 'The Odds API: ' . (is_array($events) && isset($events['message']) ? $events['message'] : 'HTTP ' . wp_remote_retrieve_response_code($res)));
	}
	return onebet_import_apply_odds($round, $events);
}

function onebet_import_apply_odds($round, $events) {
	global $wpdb;
	$prefix  = 'rounds/' . $round . '/matches';
	$now     = time() * 1000;
	$matches = array();
	foreach ($wpdb->get_results($wpdb->prepare('SELECT path, data FROM ' . onebet_table() . ' WHERE parent = %s', $prefix)) as $r) {
		$m = json_decode($r->data, true);
		if (isset($m['ko']) && $m['ko'] > $now) {
			$matches[$r->path] = $m;
		}
	}
	// Durchschnittsquote je Ereignis
	$ev = array();
	foreach ($events as $e) {
		$sum = array('h' => array(), 'd' => array(), 'a' => array());
		foreach ($e['bookmakers'] ?? array() as $b) {
			foreach ($b['markets'] ?? array() as $mk) {
				if (($mk['key'] ?? '') !== 'h2h') {
					continue;
				}
				foreach ($mk['outcomes'] ?? array() as $o) {
					$k = $o['name'] === $e['home_team'] ? 'h' : ($o['name'] === $e['away_team'] ? 'a' : (strtolower($o['name']) === 'draw' ? 'd' : ''));
					if ($k && $o['price'] > 1) {
						$sum[$k][] = (float) $o['price'];
					}
				}
			}
		}
		if ($sum['h'] && $sum['d'] && $sum['a']) {
			$ev[] = array(
				'ko'   => strtotime($e['commence_time']) * 1000,
				'home' => $e['home_team'],
				'away' => $e['away_team'],
				'odds' => array(
					'h' => round(array_sum($sum['h']) / count($sum['h']), 2),
					'd' => round(array_sum($sum['d']) / count($sum['d']), 2),
					'a' => round(array_sum($sum['a']) / count($sum['a']), 2),
					'n' => count($sum['h']),
					't' => $now,
				),
			);
		}
	}
	// Paare bewerten und gierig zuordnen
	$pairs = array();
	foreach ($ev as $i => $e) {
		foreach ($matches as $path => $m) {
			if (abs($e['ko'] - $m['ko']) > 90 * 60000) {
				continue;
			}
			$h = onebet_import_team_score($m['home'], $e['home']);
			$a = onebet_import_team_score($m['away'], $e['away']);
			if ($h + $a >= 0.9 && max($h, $a) >= 0.5) {
				$pairs[] = array($h + $a, $i, $path);
			}
		}
	}
	usort($pairs, function ($x, $y) {
		return $y[0] <=> $x[0];
	});
	$usedE = $usedM = array();
	$n     = 0;
	foreach ($pairs as $p) {
		if (isset($usedE[$p[1]]) || isset($usedM[$p[2]])) {
			continue;
		}
		$usedE[$p[1]] = $usedM[$p[2]] = true;
		$doc          = $matches[$p[2]];
		$doc['odds']  = $ev[$p[1]]['odds'];
		onebet_import_put($p[2], $doc);
		$n++;
	}
	return array('events' => count($ev), 'matched' => $n);
}

/* ---------- Verknüpfungen (Liga ↔ Tipprunde) ---------- */

function onebet_import_links() {
	$l = get_option(ONEBET_IMPORT_LINKS, array());
	return is_array($l) ? $l : array();
}

function onebet_import_save_links($links) {
	update_option(ONEBET_IMPORT_LINKS, $links, false);
}

/**
 * Importiert einen Wettbewerb. $args: source, league, season, round (vorhandene ID) oder name (neue Runde), owner, auto.
 * Gibt die Verknüpfung zurück oder WP_Error.
 */
function onebet_import_run($args) {
	if (!onebet_import_ready()) {
		return new WP_Error('onebet_import_missing', 'Das Plugin „onebet Tipprunde“ ist nicht aktiv.');
	}
	$source = $args['source'] === 'footballdata' ? 'footballdata' : 'openligadb';
	$league = preg_replace('/[^A-Za-z0-9_.-]/', '', (string) $args['league']);
	$season = (int) $args['season'];
	if ($league === '' || $season < 1900) {
		return new WP_Error('onebet_import_args', 'Bitte Liga und Saison angeben.');
	}
	$matches = onebet_import_fetch($source, $league, $season);
	if (is_wp_error($matches)) {
		return $matches;
	}
	$round = isset($args['round']) ? preg_replace('/[^A-Za-z0-9_-]/', '', (string) $args['round']) : '';
	if ($round !== '' && onebet_get('rounds/' . $round) === null) {
		return new WP_Error('onebet_import_round', 'Diese Tipprunde gibt es nicht.');
	}
	if ($round === '') {
		$name = trim((string) ($args['name'] ?? ''));
		if ($name === '') {
			$name = $matches[0]['league'];
			if (!preg_match('/\d{4}/', $name)) {
				$name .= ' ' . $season . '/' . substr((string) ($season + 1), 2);
			}
		}
		$round = onebet_import_create_round($name, $args['owner'] ?? get_current_user_id());
	}
	$stats = onebet_import_apply($round, $matches);

	$links = onebet_import_links();
	$key   = $source . ':' . $league . ':' . $season . ':' . $round;
	$links[$key] = array(
		'source'    => $source,
		'league'    => $league,
		'season'    => $season,
		'round'     => $round,
		'title'     => $matches[0]['league'],
		'auto'      => !empty($args['auto']),
		'odds'      => isset($args['odds']) && $args['odds'] !== '' ? preg_replace('/[^a-z0-9_]/', '', strtolower($args['odds'])) : onebet_import_guess_odds_sport($source, $league),
		'last_odds' => 0,
		'odds_msg'  => '',
		'last_sync' => time(),
		'last_msg'  => onebet_import_stats_text($stats, count($matches)),
		'ok'        => true,
	);
	onebet_import_save_links($links);
	return $links[$key] + array('stats' => $stats, 'key' => $key);
}

function onebet_import_stats_text($s, $total) {
	return sprintf('%d Spiele, %d neu, %d neue Ergebnisse, %d geändert', $total, $s['new'], $s['res'], $s['upd']);
}

/** Ob für diese Verknüpfung gerade ein Ergebnis fällig sein könnte. */
function onebet_import_due($link) {
	global $wpdb;
	if (time() - (int) ($link['last_sync'] ?? 0) > 12 * HOUR_IN_SECONDS) {
		return true; // Spielplanänderungen zweimal am Tag holen
	}
	$now  = time() * 1000;
	$rows = $wpdb->get_col($wpdb->prepare('SELECT data FROM ' . onebet_table() . ' WHERE parent = %s', 'rounds/' . $link['round'] . '/matches'));
	foreach ($rows as $json) {
		$m = json_decode($json, true);
		// Anpfiff mehr als 105 Minuten her, aber höchstens 3 Tage, und noch kein Ergebnis
		if (isset($m['ko']) && ($m['hg'] ?? null) === null && $now - $m['ko'] > 105 * 60000 && $now - $m['ko'] < 3 * DAY_IN_SECONDS * 1000) {
			return true;
		}
	}
	return false;
}

/** Spiele der Runde, die gerade laufen oder auf ihr Ergebnis warten (Anpfiff vor höchstens 150 Minuten). */
function onebet_import_live_ids($round) {
	global $wpdb;
	$now = time() * 1000;
	$ids = array();
	foreach ($wpdb->get_results($wpdb->prepare('SELECT path, data FROM ' . onebet_table() . ' WHERE parent = %s', 'rounds/' . $round . '/matches')) as $r) {
		$m = json_decode($r->data, true);
		if (isset($m['ko']) && ($m['hg'] ?? null) === null && $m['ko'] <= $now + 60000 && $now - $m['ko'] < 150 * 60000) {
			$ids[] = substr($r->path, strrpos($r->path, '/') + 1);
		}
	}
	return $ids;
}

/** Holt Zwischenstände der laufenden Spiele. Gibt null zurück, wenn gerade nichts läuft. */
function onebet_import_sync_live(&$link) {
	$ids = onebet_import_live_ids($link['round']);
	if (!$ids) {
		return null;
	}
	if ($link['source'] === 'footballdata') {
		$rows = onebet_import_fetch_footballdata($link['league'], $link['season'], true);
	} else {
		$rows = array();
		foreach ($ids as $id) {
			if (strpos($id, 'ol-') !== 0) {
				continue;
			}
			$m = onebet_import_http_json('https://api.openligadb.de/getmatchdata/' . (int) substr($id, 3));
			if (is_wp_error($m)) {
				return $m;
			}
			if (!empty($m['matchID'])) {
				$rows[] = onebet_import_oldb_row($m);
			}
		}
	}
	if (is_wp_error($rows)) {
		return $rows;
	}
	$link['last_live'] = time();
	return onebet_import_apply($link['round'], $rows);
}

/** Aktualisiert alle Verknüpfungen mit Auto-Update (oder eine bestimmte). */
function onebet_import_sync($only_key = null, $force = false) {
	if (!onebet_import_ready()) {
		return array();
	}
	$links = onebet_import_links();
	$done  = array();
	foreach ($links as $key => $link) {
		if ($only_key !== null && $key !== $only_key) {
			continue;
		}
		if ($only_key === null && empty($link['auto'])) {
			continue;
		}
		// Während Spiele laufen: jede Minute Zwischenstände holen
		if ($only_key === null && !$force && time() - (int) ($link['last_live'] ?? 0) >= 55 && onebet_get('rounds/' . $link['round']) !== null) {
			$live = onebet_import_sync_live($links[$key]);
			if (is_wp_error($live)) {
				$links[$key]['last_msg'] = 'Live-Fehler: ' . $live->get_error_message();
				$links[$key]['ok']       = false;
			} elseif ($live !== null) {
				$links[$key]['ok'] = true;
				$done[$key]        = $links[$key];
			}
		}
		$odds_due = !empty($link['odds']) && get_option(ONEBET_IMPORT_ODDS_KEY) && time() - (int) ($link['last_odds'] ?? 0) > 6 * HOUR_IN_SECONDS;
		if ($only_key === null && !$force && !onebet_import_due($link)) {
			if ($odds_due && onebet_get('rounds/' . $link['round']) !== null) {
				onebet_import_sync_odds($links[$key]);
				$done[$key] = $links[$key];
			}
			continue;
		}
		if (onebet_get('rounds/' . $link['round']) === null) {
			unset($links[$key]); // Tipprunde wurde gelöscht
			continue;
		}
		$matches = onebet_import_fetch($link['source'], $link['league'], $link['season']);
		if (is_wp_error($matches)) {
			$links[$key]['last_msg'] = 'Fehler: ' . $matches->get_error_message();
			$links[$key]['ok']       = false;
		} else {
			$stats                    = onebet_import_apply($link['round'], $matches);
			$links[$key]['last_msg']  = onebet_import_stats_text($stats, count($matches));
			$links[$key]['ok']        = true;
		}
		$links[$key]['last_sync'] = time();
		if (!empty($links[$key]['odds']) && get_option(ONEBET_IMPORT_ODDS_KEY) && ($force || time() - (int) ($links[$key]['last_odds'] ?? 0) > 6 * HOUR_IN_SECONDS)) {
			onebet_import_sync_odds($links[$key]);
		}
		$done[$key] = $links[$key];
	}
	onebet_import_save_links($links);
	return $done;
}

function onebet_import_sync_odds(&$link) {
	$r                 = onebet_import_odds($link['round'], $link['odds']);
	$link['last_odds'] = time();
	$link['odds_msg']  = is_wp_error($r) ? 'Quoten: ' . $r->get_error_message() : sprintf('Quoten für %d von %d Spielen', $r['matched'], $r['events']);
}

/* ---------- WP-Cron: jede Minute prüfen; abgefragt wird nur, was gerade läuft oder fällig ist ---------- */

add_filter('cron_schedules', function ($s) {
	$s['onebet_1min'] = array('interval' => MINUTE_IN_SECONDS, 'display' => 'Jede Minute (onebet)');
	return $s;
});

add_action(ONEBET_IMPORT_CRON, function () {
	onebet_import_sync();
});

add_action('init', function () {
	$ev = wp_get_scheduled_event(ONEBET_IMPORT_CRON);
	if ($ev && $ev->schedule !== 'onebet_1min') {
		wp_clear_scheduled_hook(ONEBET_IMPORT_CRON);
		$ev = false;
	}
	if (!$ev) {
		wp_schedule_event(time() + 60, 'onebet_1min', ONEBET_IMPORT_CRON);
	}
});

register_deactivation_hook(__FILE__, function () {
	wp_clear_scheduled_hook(ONEBET_IMPORT_CRON);
});

/* ---------- Admin-Seite ---------- */

add_action('admin_menu', function () {
	add_menu_page('onebet Liga-Import', 'Liga-Import', 'manage_options', 'onebet-import', 'onebet_import_page', 'dashicons-download', 58);
});

add_action('admin_post_onebet_import', function () {
	if (!current_user_can('manage_options')) {
		wp_die('Keine Rechte');
	}
	check_admin_referer('onebet_import');
	$do  = sanitize_key($_POST['do'] ?? '');
	$msg = '';
	$err = false;

	if ($do === 'import') {
		$source = sanitize_key($_POST['source'] ?? 'openligadb');
		$league = sanitize_text_field(wp_unslash($_POST['league_' . $source] ?? ''));
		$custom = sanitize_text_field(wp_unslash($_POST['league_custom'] ?? ''));
		if ($custom !== '') {
			$league = $custom;
		}
		// OpenLigaDB-Liste liefert „kürzel|saison“
		$season = (int) ($_POST['season'] ?? 0);
		if (strpos($league, '|') !== false) {
			list($league, $s) = explode('|', $league, 2);
			if (!$season) {
				$season = (int) $s;
			}
		}
		$res = onebet_import_run(array(
			'odds'   => sanitize_text_field(wp_unslash($_POST['odds'] ?? '')),
			'source' => $source,
			'league' => $league,
			'season' => $season ?: onebet_import_current_season(),
			'round'  => sanitize_text_field(wp_unslash($_POST['round'] ?? '')),
			'name'   => sanitize_text_field(wp_unslash($_POST['name'] ?? '')),
			'auto'   => !empty($_POST['auto']),
			'owner'  => get_current_user_id(),
		));
		if (is_wp_error($res)) {
			$msg = $res->get_error_message();
			$err = true;
		} else {
			$msg = $res['title'] . ' ' . $res['season'] . ' importiert: ' . $res['last_msg'] . '.';
		}
	} elseif ($do === 'sync') {
		$key  = sanitize_text_field(wp_unslash($_POST['key'] ?? ''));
		$done = onebet_import_sync($key !== '' ? $key : null, true);
		$msg  = $done ? count($done) . ' aktualisiert.' : 'Nichts zu aktualisieren.';
		foreach ($done as $d) {
			$err = $err || empty($d['ok']);
		}
		if (count($done) === 1) {
			$msg = reset($done)['last_msg'];
		}
	} elseif ($do === 'toggle' || $do === 'unlink') {
		$key   = sanitize_text_field(wp_unslash($_POST['key'] ?? ''));
		$links = onebet_import_links();
		if (isset($links[$key])) {
			if ($do === 'toggle') {
				$links[$key]['auto'] = empty($links[$key]['auto']);
				$msg                 = $links[$key]['auto'] ? 'Automatische Updates an.' : 'Automatische Updates aus.';
			} else {
				unset($links[$key]);
				$msg = 'Verknüpfung entfernt. Die Spiele bleiben in der Tipprunde.';
			}
			onebet_import_save_links($links);
		}
	} elseif ($do === 'settings') {
		update_option(ONEBET_IMPORT_KEY, sanitize_text_field(wp_unslash($_POST['fd_key'] ?? '')), false);
		update_option(ONEBET_IMPORT_ODDS_KEY, sanitize_text_field(wp_unslash($_POST['odds_key'] ?? '')), false);
		delete_transient('onebet_import_oldb_leagues');
		$msg = 'Einstellungen gespeichert.';
	}
	set_transient('onebet_import_notice_' . get_current_user_id(), array($msg, $err), 60);
	wp_safe_redirect(admin_url('admin.php?page=onebet-import'));
	exit;
});

function onebet_import_page() {
	$notice = get_transient('onebet_import_notice_' . get_current_user_id());
	delete_transient('onebet_import_notice_' . get_current_user_id());
	$links   = onebet_import_links();
	$rounds  = onebet_import_rounds();
	$presets = onebet_import_presets();
	$season  = onebet_import_current_season();
	$key     = get_option(ONEBET_IMPORT_KEY, '');
	$okey    = get_option(ONEBET_IMPORT_ODDS_KEY, '');
	$oldb    = onebet_import_openligadb_leagues();
	$form    = function ($do, $fields = array()) {
		echo '<input type="hidden" name="action" value="onebet_import"><input type="hidden" name="do" value="' . esc_attr($do) . '">';
		wp_nonce_field('onebet_import');
		foreach ($fields as $k => $v) {
			echo '<input type="hidden" name="' . esc_attr($k) . '" value="' . esc_attr($v) . '">';
		}
	};
	$post = esc_url(admin_url('admin-post.php'));
	?>
	<div class="wrap">
		<h1>onebet Liga-Import</h1>
		<?php if (!onebet_import_ready()) : ?>
			<div class="notice notice-error"><p>Bitte zuerst das Plugin „onebet Tipprunde“ aktivieren.</p></div>
		<?php endif; ?>
		<?php if ($notice && $notice[0] !== '') : ?>
			<div class="notice notice-<?php echo $notice[1] ? 'error' : 'success'; ?> is-dismissible"><p><?php echo esc_html($notice[0]); ?></p></div>
		<?php endif; ?>

		<h2>Liga importieren</h2>
		<p>Holt alle Spiele eines Wettbewerbs in eine Tipprunde. Mit „Automatisch aktualisieren“ werden Ergebnisse, verschobene Anstoßzeiten und neu feststehende Paarungen (z. B. Pokalrunden) von selbst nachgetragen.</p>
		<form method="post" action="<?php echo $post; ?>">
			<?php $form('import'); ?>
			<table class="form-table" role="presentation">
				<tr><th scope="row">Quelle</th><td>
					<label><input type="radio" name="source" value="openligadb" checked> OpenLigaDB (kostenlos, deutsche Ligen, Pokal, WM/EM)</label><br>
					<label><input type="radio" name="source" value="footballdata" <?php disabled($key === ''); ?>> football-data.org (internationale Ligen<?php echo $key === '' ? ', erst API-Schlüssel unten eintragen' : ''; ?>)</label>
				</td></tr>
				<tr><th scope="row"><label for="ol">Wettbewerb OpenLigaDB</label></th><td>
					<select name="league_openligadb" id="ol" style="max-width:100%">
						<?php if (is_array($oldb) && $oldb) : ?>
							<?php foreach ($oldb as $l) : ?>
								<option value="<?php echo esc_attr($l['shortcut'] . '|' . $l['season']); ?>" <?php selected($l['shortcut'] === 'bl1' && $l['season'] === $season); ?>><?php echo esc_html($l['name'] . ' (' . $l['shortcut'] . ', ' . $l['season'] . ')'); ?></option>
							<?php endforeach; ?>
						<?php else : ?>
							<?php foreach ($presets['openligadb'] as $c => $n) : ?>
								<option value="<?php echo esc_attr($c); ?>"><?php echo esc_html($n . ' (' . $c . ')'); ?></option>
							<?php endforeach; ?>
						<?php endif; ?>
					</select>
					<?php if (is_wp_error($oldb)) : ?><p class="description">Ligaliste nicht geladen (<?php echo esc_html($oldb->get_error_message()); ?>), Auswahl gekürzt.</p><?php endif; ?>
				</td></tr>
				<tr><th scope="row"><label for="fd">Wettbewerb football-data.org</label></th><td>
					<select name="league_footballdata" id="fd">
						<?php foreach ($presets['footballdata'] as $c => $n) : ?>
							<option value="<?php echo esc_attr($c); ?>"><?php echo esc_html($n . ' (' . $c . ')'); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description">Der kostenlose Zugang umfasst diese Wettbewerbe.</p>
				</td></tr>
				<tr><th scope="row"><label for="lc">Oder Kürzel direkt</label></th><td>
					<input type="text" name="league_custom" id="lc" class="regular-text" placeholder="z. B. bl1, dfb, em2028, PL">
				</td></tr>
				<tr><th scope="row"><label for="se">Saison</label></th><td>
					<input type="number" name="season" id="se" min="2000" max="2100" placeholder="<?php echo esc_attr($season); ?>">
					<p class="description">Startjahr der Saison, z. B. <?php echo esc_html($season . ' für ' . $season . '/' . substr((string) ($season + 1), 2)); ?>. Leer lassen: bei OpenLigaDB die Saison aus der Liste, sonst <?php echo esc_html($season); ?>.</p>
				</td></tr>
				<tr><th scope="row"><label for="rd">In Tipprunde</label></th><td>
					<select name="round" id="rd">
						<option value="">Neue Tipprunde anlegen</option>
						<?php foreach ($rounds as $id => $n) : ?>
							<option value="<?php echo esc_attr($id); ?>"><?php echo esc_html($n); ?></option>
						<?php endforeach; ?>
					</select>
					<input type="text" name="name" class="regular-text" placeholder="Name der neuen Runde (leer = Liganame)">
				</td></tr>
				<tr><th scope="row"><label for="os">Quoten</label></th><td>
					<input type="text" name="odds" id="os" class="regular-text" placeholder="automatisch, z. B. soccer_germany_bundesliga" <?php disabled($okey === ''); ?>>
					<p class="description"><?php echo $okey === '' ? 'Für Quoten unten einen Schlüssel von The Odds API eintragen.' : 'Sport-Key von The Odds API. Leer: wird aus dem Liga-Kürzel abgeleitet. Quoten werden alle 6 Stunden für kommende Spiele geholt und beim Tippen angezeigt.'; ?></p>
				</td></tr>
				<tr><th scope="row">Updates</th><td>
					<label><input type="checkbox" name="auto" value="1" checked> Ergebnisse und Spielplan automatisch aktualisieren</label>
				</td></tr>
			</table>
			<?php submit_button('Importieren'); ?>
		</form>

		<h2>Verknüpfte Wettbewerbe</h2>
		<?php if (!$links) : ?>
			<p>Noch nichts importiert.</p>
		<?php else : ?>
			<table class="widefat striped">
				<thead><tr><th>Wettbewerb</th><th>Tipprunde</th><th>Automatisch</th><th>Letzter Abgleich</th><th></th></tr></thead>
				<tbody>
				<?php foreach ($links as $k => $l) : ?>
					<tr>
						<td><b><?php echo esc_html($l['title']); ?></b><br><span class="description"><?php echo esc_html(onebet_import_source_label($l['source']) . ' · ' . $l['league'] . ' · ' . $l['season']); ?></span></td>
						<td><?php echo esc_html($rounds[$l['round']] ?? $l['round']); ?></td>
						<td><?php echo !empty($l['auto']) ? 'an' : 'aus'; ?></td>
						<td><?php echo esc_html(wp_date('d.m.Y H:i', (int) $l['last_sync'])); ?><br><span style="color:<?php echo empty($l['ok']) ? '#b32d2e' : '#50575e'; ?>"><?php echo esc_html($l['last_msg']); ?></span><?php if (!empty($l['odds_msg'])) : ?><br><span class="description"><?php echo esc_html($l['odds_msg']); ?></span><?php endif; ?></td>
						<td style="white-space:nowrap">
							<form method="post" action="<?php echo $post; ?>" style="display:inline"><?php $form('sync', array('key' => $k)); ?><button class="button">Jetzt abgleichen</button></form>
							<form method="post" action="<?php echo $post; ?>" style="display:inline"><?php $form('toggle', array('key' => $k)); ?><button class="button"><?php echo !empty($l['auto']) ? 'Auto aus' : 'Auto an'; ?></button></form>
							<form method="post" action="<?php echo $post; ?>" style="display:inline" onsubmit="return confirm('Verknüpfung entfernen? Die Spiele bleiben erhalten.')"><?php $form('unlink', array('key' => $k)); ?><button class="button-link button-link-delete">Entfernen</button></form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php $next = wp_next_scheduled(ONEBET_IMPORT_CRON); ?>
			<p class="description">Live-Stände laufender Spiele jede Minute, Ergebnisse sobald fällig, kompletter Spielplan zweimal am Tag. WP-Cron läuft nur bei Seitenaufrufen; die Tippspiel-Seite fragt alle 20 Sekunden nach, solange sie offen ist. Für zuverlässige Updates ohne Besucher einen Server-Cronjob einrichten (siehe README).<?php echo $next ? ' Nächste Prüfung: ' . esc_html(wp_date('H:i', $next)) . ' Uhr.' : ''; ?></p>
		<?php endif; ?>

		<h2>Einstellungen</h2>
		<form method="post" action="<?php echo $post; ?>">
			<?php $form('settings'); ?>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><label for="fk">football-data.org API-Schlüssel</label></th><td>
					<input type="text" name="fd_key" id="fk" class="regular-text" value="<?php echo esc_attr($key); ?>" autocomplete="off">
					<p class="description">Optional. Kostenlos nach Registrierung auf football-data.org. Für die Bundesliga reicht OpenLigaDB.</p>
				</td></tr>
				<tr><th scope="row"><label for="ok">The Odds API Schlüssel</label></th><td>
					<input type="text" name="odds_key" id="ok" class="regular-text" value="<?php echo esc_attr($okey); ?>" autocomplete="off">
					<p class="description">Optional, für Quoten. Kostenloser Zugang (500 Abfragen im Monat) auf the-odds-api.com. Pro Liga etwa 120 Abfragen im Monat.<?php $left = get_option('onebet_import_odds_left'); echo $left !== false && $left !== '' ? ' Noch übrig: ' . esc_html($left) . '.' : ''; ?></p>
				</td></tr>
			</table>
			<?php submit_button('Speichern', 'secondary'); ?>
		</form>
	</div>
	<?php
}

/* ---------- WP-CLI: wp onebet-import ... ---------- */

if (defined('WP_CLI') && WP_CLI) {
	WP_CLI::add_command('onebet-import', new class {
		/**
		 * Listet die Fußball-Wettbewerbe von OpenLigaDB.
		 *
		 * ## OPTIONS
		 * [--season=<jahr>]
		 * : Nur diese Saison.
		 */
		public function leagues($args, $assoc) {
			$l = onebet_import_openligadb_leagues(true);
			if (is_wp_error($l)) {
				WP_CLI::error($l->get_error_message());
			}
			if (!empty($assoc['season'])) {
				$l = array_values(array_filter($l, function ($x) use ($assoc) {
					return $x['season'] === (int) $assoc['season'];
				}));
			}
			WP_CLI\Utils\format_items('table', $l, array('shortcut', 'season', 'name'));
		}

		/**
		 * Importiert einen Wettbewerb in eine Tipprunde.
		 *
		 * ## OPTIONS
		 * <liga>
		 * : Kürzel, z. B. bl1, bl2, dfb (OpenLigaDB) oder PL, CL (football-data.org).
		 * [--season=<jahr>]
		 * : Startjahr der Saison. Standard: laufende Saison.
		 * [--source=<quelle>]
		 * : openligadb (Standard) oder footballdata.
		 * [--round=<id>]
		 * : In diese vorhandene Tipprunde. Ohne: neue Runde.
		 * [--name=<name>]
		 * : Name der neuen Runde.
		 * [--owner=<user-id>]
		 * : Besitzer der neuen Runde. Standard: erster Admin.
		 * [--odds=<sport-key>]
		 * : Sport-Key bei The Odds API. Standard: aus dem Kürzel abgeleitet.
		 *
		 * [--no-auto]
		 * : Keine automatischen Updates.
		 */
		public function import($args, $assoc) {
			$owner = isset($assoc['owner']) ? (int) $assoc['owner'] : 0;
			if (!$owner) {
				$admins = get_users(array('role' => 'administrator', 'number' => 1, 'orderby' => 'ID'));
				$owner  = $admins ? $admins[0]->ID : 1;
			}
			$res = onebet_import_run(array(
				'source' => $assoc['source'] ?? 'openligadb',
				'league' => $args[0],
				'season' => $assoc['season'] ?? onebet_import_current_season(),
				'round'  => $assoc['round'] ?? '',
				'name'   => $assoc['name'] ?? '',
				'owner'  => $owner,
				'auto'   => WP_CLI\Utils\get_flag_value($assoc, 'auto', true),
				'odds'   => $assoc['odds'] ?? '',
			));
			if (is_wp_error($res)) {
				WP_CLI::error($res->get_error_message());
			}
			WP_CLI::success($res['title'] . ' ' . $res['season'] . ' → Tipprunde ' . $res['round'] . ': ' . $res['last_msg']);
		}

		/**
		 * Gleicht alle automatisch aktualisierten Wettbewerbe jetzt ab.
		 */
		public function sync() {
			$done = onebet_import_sync(null, true);
			foreach ($done as $k => $d) {
				WP_CLI::log($d['title'] . ' ' . $d['season'] . ': ' . $d['last_msg']);
			}
			WP_CLI::success(count($done) . ' abgeglichen.');
		}

		/**
		 * Zeigt die verknüpften Wettbewerbe.
		 */
		public function status() {
			$rows = array();
			foreach (onebet_import_links() as $l) {
				$rows[] = array(
					'wettbewerb' => $l['title'] . ' ' . $l['season'],
					'quelle'     => $l['source'] . ':' . $l['league'],
					'runde'      => $l['round'],
					'auto'       => !empty($l['auto']) ? 'an' : 'aus',
					'abgleich'   => wp_date('d.m.Y H:i', (int) $l['last_sync']),
					'meldung'    => $l['last_msg'],
				);
			}
			WP_CLI\Utils\format_items('table', $rows, array('wettbewerb', 'quelle', 'runde', 'auto', 'abgleich', 'meldung'));
		}
	});
}
