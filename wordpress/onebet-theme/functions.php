<?php
if (!defined('ABSPATH')) {
	exit;
}

add_action('after_setup_theme', function () {
	add_theme_support('title-tag');
	add_theme_support('html5', array('search-form', 'gallery', 'caption', 'style', 'script'));
	register_nav_menus(array(
		'main'   => 'Hauptmenü',
		'footer' => 'Footer',
	));
});

function onebet_fonts_url() {
	return 'https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700&family=Barlow:wght@400;500;600;700&display=swap';
}

add_action('wp_enqueue_scripts', function () {
	wp_enqueue_style('onebet-fonts', onebet_fonts_url(), array(), null);
	wp_enqueue_style('onebet', get_stylesheet_uri(), array(), wp_get_theme()->get('Version'));
});

/** Link zur Tippspiel-Seite (vom onebet-Plugin angelegt). */
function onebet_game_url() {
	$ids = get_posts(array('post_type' => 'page', 'meta_key' => '_wp_page_template', 'meta_value' => 'onebet-tippspiel.php', 'numberposts' => 1, 'fields' => 'ids'));
	return $ids ? get_permalink($ids[0]) : home_url('/');
}

function onebet_logo() {
	return '<svg width="38" height="38" viewBox="0 0 40 40" aria-hidden="true"><circle cx="20" cy="20" r="18" fill="#fff"/><polygon points="20,12 27,17 24.5,25 15.5,25 13,17" fill="#10201a"/><path d="M20 12V3M27 17l8-3M24.5 25l5 7M15.5 25l-5 7M13 17l-8-3" stroke="#10201a" stroke-width="2"/></svg>';
}

/* Menü-Ersatz, solange kein Menü zugewiesen ist */
function onebet_fallback_menu() {
	echo '<ul class="menu">';
	echo '<li><a href="' . esc_url(home_url('/')) . '">Start</a></li>';
	echo '<li><a href="' . esc_url(onebet_game_url()) . '">Tippspiel</a></li>';
	$rules = get_page_by_path('regeln');
	if ($rules) {
		echo '<li><a href="' . esc_url(get_permalink($rules)) . '">Regeln</a></li>';
	}
	echo '</ul>';
}

/* ---------- Anmelden und Registrieren im onebet-Look ---------- */

add_action('login_enqueue_scripts', function () {
	wp_enqueue_style('onebet-fonts', onebet_fonts_url(), array(), null);
	$css = 'body.login{background:#0f4d34;background-image:repeating-linear-gradient(90deg,#0f4d34 0 80px,#0b3d29 80px 160px);font-family:Barlow,system-ui,sans-serif}'
		. '.login h1 a{background:none!important;width:auto!important;height:auto!important;text-indent:0!important;font:700 52px/1 "Barlow Condensed",sans-serif;color:#fff!important;text-decoration:none}'
		. '.login h1 a::after{content:"";}'
		. '.login form{border-radius:12px;border:0;box-shadow:0 10px 30px rgba(0,0,0,.25)}'
		. '.login #nav a,.login #backtoblog a,.login .privacy-policy-page-link a{color:#fff!important}'
		. '.wp-core-ui .button-primary{background:#ffd400!important;border-color:#ffd400!important;color:#10201a!important;font-weight:700;min-height:40px;padding:0 18px!important}'
		. '.login .message,.login .notice{border-left-color:#ffd400}';
	wp_add_inline_style('login', $css);
});
add_filter('login_headerurl', function () {
	return home_url('/');
});
add_filter('login_headertext', function () {
	return 'onebet';
});

/* Spieler landen nach Anmeldung und Registrierung direkt im Tippspiel */
add_filter('login_redirect', function ($to, $requested, $user) {
	if ($user instanceof WP_User && !$user->has_cap('edit_posts') && (empty($requested) || strpos($requested, 'wp-admin') !== false)) {
		return onebet_game_url();
	}
	return $to;
}, 10, 3);
add_filter('registration_redirect', function () {
	return wp_login_url(onebet_game_url()) . '&checkemail=registered';
});

/* Spieler sehen weder Admin-Leiste noch Dashboard */
add_filter('show_admin_bar', function ($show) {
	return current_user_can('edit_posts') ? $show : false;
});
add_action('admin_init', function () {
	if (!current_user_can('edit_posts') && !wp_doing_ajax() && !(defined('DOING_CRON') && DOING_CRON)) {
		$path = isset($_SERVER['PHP_SELF']) ? basename(sanitize_text_field(wp_unslash($_SERVER['PHP_SELF']))) : '';
		if ($path !== 'profile.php' && $path !== 'admin-post.php') {
			wp_safe_redirect(onebet_game_url());
			exit;
		}
	}
});
