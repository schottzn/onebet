<?php
/**
 * Plugin Name: onebet Tipprunde
 * Description: Fußball-Tippspiel mit Tipprunden, Tipps bis Anpfiff, Tabelle und Bonusfragen. Alle Daten liegen in eigenen Tabellen der WordPress-Datenbank. Legt beim Aktivieren die Seiten der onebet-Webseite an.
 * Version: 2.0.1
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * Text Domain: onebet
 */

if (!defined('ABSPATH')) {
	exit;
}

define('ONEBET_VERSION', '2.0.1');
define('ONEBET_DB_VERSION', '2.0.1');
define('ONEBET_DIR', plugin_dir_path(__FILE__));
define('ONEBET_TEMPLATE', 'onebet-tippspiel.php');

require_once ONEBET_DIR . 'includes/db.php';
require_once ONEBET_DIR . 'includes/api.php';
require_once ONEBET_DIR . 'includes/setup.php';
if (defined('WP_CLI') && WP_CLI) {
	require_once ONEBET_DIR . 'includes/cli.php';
}

/* ---------- Installation und Update ---------- */

function onebet_install() {
	onebet_db_upgrade();
	if (!get_option('onebet_site_setup')) {
		onebet_setup_site();
		update_option('onebet_site_setup', ONEBET_VERSION);
	}
}
register_activation_hook(__FILE__, 'onebet_install');

// Beim Hochladen einer neuen Version läuft der Aktivierungs-Hook nicht: Schema daher hier prüfen.
add_action('plugins_loaded', function () {
	if (get_option('onebet_db_version') !== ONEBET_DB_VERSION) {
		onebet_db_upgrade();
	}
});

/* ---------- Rechte ---------- */

function onebet_is_admin() {
	return current_user_can('manage_options');
}

/** Wer neue Tipprunden anlegen darf. Standard: Autoren und höher. Mit dem Filter „onebet_can_create_round“ änderbar. */
function onebet_can_create() {
	return (bool) apply_filters('onebet_can_create_round', current_user_can('publish_posts'));
}

/** Darf der angemeldete Benutzer diese Runde verwalten (Spiele, Ergebnisse, Bonusfragen, Einstellungen)? */
function onebet_can_manage($round) {
	return is_array($round) && ((int) $round['owner_id'] === get_current_user_id() || onebet_is_admin());
}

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
