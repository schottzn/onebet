<?php
/**
 * Template für die Tippspiel-Seite: liefert die onebet-App als eigene Seite aus.
 */
if (!defined('ABSPATH')) {
	exit;
}

// Wer nicht angemeldet ist, landet auf der Anmeldeseite und kommt danach zurück.
if (!is_user_logged_in()) {
	auth_redirect();
}

nocache_headers();

$onebet_user   = wp_get_current_user();
$onebet_config = array(
	'rest'         => esc_url_raw(rest_url('onebet/v2/')),
	'nonce'        => wp_create_nonce('wp_rest'),
	'me'           => (string) $onebet_user->ID,
	'admin'        => current_user_can('manage_options'),
	'canCreate'    => onebet_can_create(),
	'account'      => html_entity_decode(wp_logout_url(home_url('/'))),
	'accountLabel' => 'Abmelden',
	'importRest'   => function_exists('onebet_import_ready') ? esc_url_raw(rest_url('onebet/v1/import/')) : '',
	'links'        => array_values(array_filter(array(
		array('label' => 'Start', 'url' => home_url('/')),
		get_page_by_path('regeln') ? array('label' => 'Regeln', 'url' => get_permalink(get_page_by_path('regeln'))) : null,
	))),
);

$onebet_html = file_get_contents(ONEBET_DIR . 'app.html');
$onebet_tag  = '<script>window.ONEBET=' . wp_json_encode($onebet_config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . ';</script>';
$onebet_html = str_replace('</head>', $onebet_tag . "\n</head>", $onebet_html);

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- eigene, statische App-Datei
echo $onebet_html;
