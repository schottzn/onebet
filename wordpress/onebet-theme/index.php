<?php get_header(); ?>
<main class="content wrap narrow">
	<?php if (have_posts()) : while (have_posts()) : the_post(); ?>
		<article <?php post_class(); ?>>
			<h1><?php the_title(); ?></h1>
			<?php the_content(); ?>
		</article>
	<?php endwhile; else : ?>
		<h1>Nichts gefunden</h1>
		<p><a href="<?php echo esc_url(home_url('/')); ?>">Zur Startseite</a></p>
	<?php endif; ?>
</main>
<?php get_footer(); ?>
