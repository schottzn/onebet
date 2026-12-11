<footer class="site-foot pitch">
	<div class="wrap">
		<span>&copy; <?php echo esc_html(gmdate('Y')); ?> <?php bloginfo('name'); ?></span>
		<?php
		wp_nav_menu(array(
			'theme_location' => 'footer',
			'container'      => false,
			'menu_class'     => 'menu',
			'depth'          => 1,
			'fallback_cb'    => false,
		));
		?>
	</div>
</footer>
<?php wp_footer(); ?>
</body>
</html>
