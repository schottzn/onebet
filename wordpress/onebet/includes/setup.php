<?php
if (!defined('ABSPATH')) {
	exit;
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
