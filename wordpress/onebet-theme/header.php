<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo('charset'); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<div class="pitch">
	<div class="wrap site-head">
		<a class="brand" href="<?php echo esc_url(home_url('/')); ?>"><?php echo onebet_logo(); // phpcs:ignore ?><span>one<b>bet</b></span></a>
		<nav aria-label="Hauptmenü">
			<?php
			wp_nav_menu(array(
				'theme_location' => 'main',
				'container'      => false,
				'menu_class'     => 'menu',
				'depth'          => 1,
				'fallback_cb'    => 'onebet_fallback_menu',
			));
			?>
		</nav>
	</div>
<?php if (!is_front_page()) : ?>
</div>
<?php endif; ?>
