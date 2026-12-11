<?php
/**
 * Plugin Name: onebet Tipprunde
 * Description: Fußball-Tippspiel mit Tipprunden, Tipps bis Anpfiff, Tabelle und Bonusfragen. Legt beim Aktivieren die Seite „Tippspiel“ an. Jede Seite mit dem Template „onebet Tippspiel“ zeigt das Spiel.
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * Text Domain: onebet
 */

if (!defined('ABSPATH')) {
	exit;
}

define('ONEBET_VERSION', '1.0.0');
define('ONEBET_DIR', plugin_dir_path(__FILE__));
define('ONEBET_TEMPLATE', 'onebet-tippspiel.php');

/* ---------- Datenbank ---------- */

function onebet_table() {
	global $wpdb;
	return $wpdb->prefix . 'onebet_docs';
}

function onebet_install() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table   = onebet_table();
	$charset = $wpdb->get_charset_collate();
	dbDelta("CREATE TABLE $table (
		path varchar(191) NOT NULL,
		parent varchar(191) NOT NULL,
		data longtext NOT NULL,
		updated bigint(20) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY  (path),
		KEY parent (parent)
	) $charset;");
	update_option('onebet_db_version', ONEBET_VERSION);

	if (!get_option('onebet_site_setup')) {
		onebet_setup_site();
		update_option('onebet_site_setup', ONEBET_VERSION);
	}
}

/** Legt einmalig die Seiten, Menüs und Einstellungen der onebet-Webseite an. */
function onebet_setup_site() {
	$page = function ($slug, $title, $content, $template = '') {
		$found = get_page_by_path($slug);
		if ($found) {
			return $found->ID;
		}
		$id = wp_insert_post(array(
			'post_type'    => 'page',
			'post_title'   => $title,
			'post_name'    => $slug,
			'post_status'  => 'publish',
			'post_content' => $content,
		));
		if ($id && !is_wp_error($id) && $template) {
			update_post_meta($id, '_wp_page_template', $template);
		}
		return is_wp_error($id) ? 0 : $id;
	};

	$blank = function ($label) {
		return '<span class="blank">' . esc_html($label) . '</span>';
	};

	$start = $page('start', 'Start', '');
	$game  = $page('tippspiel', 'Tippspiel', '', ONEBET_TEMPLATE);
	$rules = $page('regeln', 'Regeln', implode("\n\n", array(
		'<!-- wp:paragraph --><p>Getippt wird das Endergebnis nach regulärer Spielzeit, also nach 90 Minuten plus Nachspielzeit. Verlängerung und Elfmeterschießen zählen nicht.</p><!-- /wp:paragraph -->',
		'<!-- wp:heading --><h2>Bis wann kann ich tippen?</h2><!-- /wp:heading -->',
		'<!-- wp:paragraph --><p>Jeder Tipp lässt sich bis zum Anpfiff des Spiels ändern. Danach ist er gesperrt und für alle Mitspieler sichtbar.</p><!-- /wp:paragraph -->',
		'<!-- wp:heading --><h2>Punkte</h2><!-- /wp:heading -->',
		'<!-- wp:list --><ul><li>Exaktes Ergebnis: 4 Punkte</li><li>Richtige Tordifferenz: 3 Punkte (zum Beispiel 2:1 getippt, 3:2 gespielt)</li><li>Richtige Tendenz: 2 Punkte (Sieg, Niederlage oder Unentschieden richtig)</li><li>Falsche Tendenz oder kein Tipp: 0 Punkte</li></ul><!-- /wp:list -->',
		'<!-- wp:paragraph --><p>Ein nicht exakt getipptes Unentschieden zählt als Tendenz. Der Spielleiter kann die Punkte für jede Tipprunde anders einstellen.</p><!-- /wp:paragraph -->',
		'<!-- wp:heading --><h2>Bonusfragen</h2><!-- /wp:heading -->',
		'<!-- wp:paragraph --><p>Zu manchen Runden gibt es Bonusfragen, etwa nach dem Meister oder Torschützenkönig. Sie haben eine eigene Frist und bringen Extrapunkte.</p><!-- /wp:paragraph -->',
		'<!-- wp:heading --><h2>Tabelle</h2><!-- /wp:heading -->',
		'<!-- wp:paragraph --><p>Gewertet wird die Summe aller Punkte. Bei Gleichstand liegt vorn, wer mehr exakte Ergebnisse getippt hat.</p><!-- /wp:paragraph -->',
	)));
	$imprint = $page('impressum', 'Impressum', implode("\n\n", array(
		'<!-- wp:paragraph --><p><strong>Bitte vor dem Livegang ausfüllen.</strong> Die Angaben unten sind Platzhalter.</p><!-- /wp:paragraph -->',
		'<!-- wp:heading --><h2>Angaben gemäß § 5 DDG</h2><!-- /wp:heading -->',
		'<!-- wp:paragraph --><p>' . $blank('Name / Firma') . '<br>' . $blank('Straße und Hausnummer') . '<br>' . $blank('PLZ und Ort') . '</p><!-- /wp:paragraph -->',
		'<!-- wp:heading --><h2>Kontakt</h2><!-- /wp:heading -->',
		'<!-- wp:paragraph --><p>Telefon: ' . $blank('Telefonnummer') . '<br>E-Mail: ' . $blank('E-Mail-Adresse') . '</p><!-- /wp:paragraph -->',
		'<!-- wp:heading --><h2>Verantwortlich für den Inhalt</h2><!-- /wp:heading -->',
		'<!-- wp:paragraph --><p>' . $blank('Name und Anschrift') . '</p><!-- /wp:paragraph -->',
	)));
	$privacy = $page('datenschutz', 'Datenschutz', implode("\n\n", array(
		'<!-- wp:paragraph --><p><strong>Bitte vor dem Livegang durch eine vollständige Datenschutzerklärung ersetzen.</strong> Die Punkte unten beschreiben, was diese Seite technisch verarbeitet.</p><!-- /wp:paragraph -->',
		'<!-- wp:heading --><h2>Verantwortlicher</h2><!-- /wp:heading -->',
		'<!-- wp:paragraph --><p>' . $blank('Name, Anschrift, E-Mail') . '</p><!-- /wp:paragraph -->',
		'<!-- wp:heading --><h2>Was gespeichert wird</h2><!-- /wp:heading -->',
		'<!-- wp:list --><ul><li>Benutzerkonto: Benutzername, E-Mail-Adresse, Passwort (verschlüsselt)</li><li>Tippspiel: Tipprunden, Spiele, deine Tipps und Antworten auf Bonusfragen</li><li>Anmelde-Cookies, damit du eingeloggt bleibst</li><li>Schriftarten werden von Google Fonts geladen</li></ul><!-- /wp:list -->',
		'<!-- wp:paragraph --><p>Deine Tipps sind für die anderen Mitspieler sichtbar, sobald das jeweilige Spiel angepfiffen wurde.</p><!-- /wp:paragraph -->',
	)));

	if ($start) {
		update_option('show_on_front', 'page');
		update_option('page_on_front', $start);
	}
	if ($privacy) {
		update_option('wp_page_for_privacy_policy', $privacy);
	}
	update_option('users_can_register', 1);
	update_option('default_role', 'subscriber');
	update_option('blogdescription', 'Die Tipprunde');
	if (!get_option('permalink_structure')) {
		update_option('permalink_structure', '/%postname%/');
	}
	flush_rewrite_rules();

	// Menüs anlegen und dem onebet-Theme zuweisen
	$menus = array(
		'main'   => array('onebet Hauptmenü', array($start, $game, $rules)),
		'footer' => array('onebet Footer', array($rules, $imprint, $privacy)),
	);
	$locations = get_theme_mod('nav_menu_locations', array());
	foreach ($menus as $loc => $def) {
		$menu = wp_get_nav_menu_object($def[0]);
		$mid  = $menu ? $menu->term_id : wp_create_nav_menu($def[0]);
		if (is_wp_error($mid)) {
			continue;
		}
		if (!$menu) {
			foreach (array_filter($def[1]) as $pid) {
				wp_update_nav_menu_item($mid, 0, array(
					'menu-item-object-id' => $pid,
					'menu-item-object'    => 'page',
					'menu-item-type'      => 'post_type',
					'menu-item-status'    => 'publish',
				));
			}
		}
		$locations[$loc] = $mid;
	}
	set_theme_mod('nav_menu_locations', $locations);
	update_option('onebet_menu_locations', $locations);
}

// Menüs auch zuweisen, wenn das Theme erst nach dem Plugin aktiviert wird
add_action('after_switch_theme', function () {
	$locations = get_option('onebet_menu_locations');
	if (is_array($locations) && get_stylesheet() === 'onebet-theme') {
		set_theme_mod('nav_menu_locations', array_merge(get_theme_mod('nav_menu_locations', array()), $locations));
	}
});
register_activation_hook(__FILE__, 'onebet_install');

function onebet_valid_path($path, $even) {
	if (!is_string($path) || strlen($path) > 191 || !preg_match('#^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*$#', $path)) {
		return false;
	}
	$n = count(explode('/', $path));
	return $even ? ($n % 2 === 0) : ($n % 2 === 1);
}

function onebet_get($path) {
	global $wpdb;
	$row = $wpdb->get_var($wpdb->prepare('SELECT data FROM ' . onebet_table() . ' WHERE path = %s', $path));
	return $row === null ? null : json_decode($row, true);
}

/* ---------- Rechte ---------- */

function onebet_is_admin() {
	return current_user_can('manage_options');
}

/** Wer neue Tipprunden anlegen darf. Standard: Autoren und höher. Mit dem Filter „onebet_can_create_round“ änderbar. */
function onebet_can_create() {
	return (bool) apply_filters('onebet_can_create_round', current_user_can('publish_posts'));
}

function onebet_can_write($path, $deleting) {
	$uid  = (string) get_current_user_id();
	$segs = explode('/', $path);
	$n    = count($segs);

	if ($segs[0] === 'tips' && $n === 2) {
		return $segs[1] === $uid || ($deleting && onebet_is_admin());
	}
	if ($segs[0] === 'rounds' && $n === 2) {
		$round = onebet_get($path);
		if ($round === null) {
			return !$deleting && onebet_can_create();
		}
		return (isset($round['owner']) && (string) $round['owner'] === $uid) || onebet_is_admin();
	}
	if ($segs[0] === 'rounds' && $n === 4 && $segs[2] === 'matches') {
		$round = onebet_get('rounds/' . $segs[1]);
		return $round !== null && ((isset($round['owner']) && (string) $round['owner'] === $uid) || onebet_is_admin());
	}
	return false;
}

/* ---------- REST-Schnittstelle ---------- */

add_action('rest_api_init', function () {
	$logged_in = function () {
		return is_user_logged_in();
	};

	register_rest_route('onebet/v1', '/col', array(
		'methods'             => 'GET',
		'permission_callback' => $logged_in,
		'callback'            => function (WP_REST_Request $req) {
			global $wpdb;
			$path = (string) $req->get_param('path');
			if (!onebet_valid_path($path, false)) {
				return new WP_Error('onebet_path', 'Ungültiger Pfad', array('status' => 400));
			}
			$rows = $wpdb->get_results($wpdb->prepare('SELECT path, data FROM ' . onebet_table() . ' WHERE parent = %s', $path));
			$out  = array();
			foreach ($rows as $r) {
				$parts = explode('/', $r->path);
				$out[] = array('id' => end($parts), 'data' => json_decode($r->data));
			}
			return $out;
		},
	));

	register_rest_route('onebet/v1', '/doc', array(
		array(
			'methods'             => 'PUT',
			'permission_callback' => $logged_in,
			'callback'            => function (WP_REST_Request $req) {
				global $wpdb;
				$path = (string) $req->get_param('path');
				if (!onebet_valid_path($path, true)) {
					return new WP_Error('onebet_path', 'Ungültiger Pfad', array('status' => 400));
				}
				if (!onebet_can_write($path, false)) {
					return new WP_Error('onebet_forbidden', 'Dafür fehlen dir die Rechte.', array('status' => 403));
				}
				// Als Objekt dekodieren, damit leere Objekte {} nicht zu Listen [] werden.
				$data = json_decode($req->get_body());
				if (!is_object($data)) {
					return new WP_Error('onebet_data', 'Ungültige Daten', array('status' => 400));
				}
				// Eine neue Tipprunde gehört immer dem, der sie anlegt.
				if (preg_match('#^rounds/[^/]+$#', $path)) {
					$old           = onebet_get($path);
					$data->owner = $old !== null && isset($old['owner']) ? (string) $old['owner'] : (string) get_current_user_id();
				}
				$json = wp_json_encode($data);
				if ($json === false || strlen($json) > 500000) {
					return new WP_Error('onebet_size', 'Daten zu groß', array('status' => 413));
				}
				$parent = substr($path, 0, strrpos($path, '/'));
				$wpdb->replace(onebet_table(), array(
					'path'    => $path,
					'parent'  => $parent,
					'data'    => $json,
					'updated' => time(),
				), array('%s', '%s', '%s', '%d'));
				return array('ok' => true);
			},
		),
		array(
			'methods'             => 'DELETE',
			'permission_callback' => $logged_in,
			'callback'            => function (WP_REST_Request $req) {
				global $wpdb;
				$path = (string) $req->get_param('path');
				if (!onebet_valid_path($path, true)) {
					return new WP_Error('onebet_path', 'Ungültiger Pfad', array('status' => 400));
				}
				if (!onebet_can_write($path, true)) {
					return new WP_Error('onebet_forbidden', 'Dafür fehlen dir die Rechte.', array('status' => 403));
				}
				$wpdb->delete(onebet_table(), array('path' => $path), array('%s'));
				return array('ok' => true);
			},
		),
	));

	register_rest_route('onebet/v1', '/names', array(
		'methods'             => 'GET',
		'permission_callback' => $logged_in,
		'callback'            => function (WP_REST_Request $req) {
			$out = array();
			$ids = array_slice(array_filter(array_map('absint', explode(',', (string) $req->get_param('ids')))), 0, 500);
			foreach ($ids as $id) {
				$u                    = get_userdata($id);
				$out[(string) $id]    = array('name' => $u ? $u->display_name : '');
			}
			return (object) $out;
		},
	));
});

/* ---------- Seitentemplate ---------- */

add_filter('theme_page_templates', function ($templates) {
	$templates[ONEBET_TEMPLATE] = 'onebet Tippspiel';
	return $templates;
});

add_filter('template_include', function ($template) {
	if (is_singular('page') && get_page_template_slug() === ONEBET_TEMPLATE) {
		return ONEBET_DIR . 'templates/tippspiel.php';
	}
	return $template;
});
