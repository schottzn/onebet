<?php
get_header();
$onebet_game = onebet_game_url();
$onebet_s    = apply_filters('onebet_default_scoring', array('e' => 4, 'd' => 3, 't' => 2));
?>
	<section class="wrap hero">
		<div>
			<h1>Die Tipprunde für deine Leute</h1>
			<p>Tippe jedes Spiel bis zum Anpfiff, sammle Punkte für exakte Ergebnisse, die richtige Tordifferenz oder die Tendenz und schau, wer am Ende oben steht.</p>
			<div class="cta">
				<?php if (is_user_logged_in()) : ?>
					<a class="btn" href="<?php echo esc_url($onebet_game); ?>">Zum Tippspiel</a>
				<?php else : ?>
					<?php if (get_option('users_can_register')) : ?>
						<a class="btn" href="<?php echo esc_url(wp_registration_url()); ?>">Kostenlos mitspielen</a>
					<?php endif; ?>
					<a class="btn ghost" href="<?php echo esc_url(wp_login_url($onebet_game)); ?>">Anmelden</a>
				<?php endif; ?>
			</div>
		</div>
		<div class="board" aria-label="Beispiel-Spieltag">
			<div><small>Sa 15:30 · Beispiel</small><span>FC Musterstadt</span><b>2 : 1</b><span>SV Beispielhausen</span></div>
			<div><small>Sa 18:30 · Beispiel</small><span>TSV Nordheim</span><b>0 : 0</b><span>Eintracht Südfeld</span></div>
			<div><small>So 17:30 · Beispiel</small><span>Union Westdorf</span><b>1 : 3</b><span>VfB Osttal</span></div>
		</div>
	</section>
</div>
<main>
	<section class="band">
		<div class="wrap">
			<h2>So funktioniert's</h2>
			<ol class="steps">
				<li><h3>Registrieren</h3>Konto anlegen, mit E-Mail bestätigen, fertig.</li>
				<li><h3>Tipprunde beitreten</h3>Runde auswählen und mit einem Klick beitreten.</li>
				<li><h3>Tippen</h3>Ergebnisse eintragen, bis zum Anpfiff jederzeit änderbar.</li>
				<li><h3>Punkte sammeln</h3>Die Tabelle rechnet nach jedem Ergebnis neu.</li>
			</ol>
		</div>
	</section>
	<section class="band alt">
		<div class="wrap">
			<h2>Punkte pro Spiel</h2>
			<p>Standard-Wertung. Der Spielleiter kann sie für jede Tipprunde anpassen.</p>
			<div class="pts">
				<div><span>Exaktes Ergebnis</span><i style="width:100%"></i><b><?php echo (int) $onebet_s['e']; ?></b></div>
				<div><span>Tordifferenz</span><i style="width:<?php echo (int) round($onebet_s['d'] / max(1, $onebet_s['e']) * 100); ?>%"></i><b><?php echo (int) $onebet_s['d']; ?></b></div>
				<div><span>Tendenz</span><i style="width:<?php echo (int) round($onebet_s['t'] / max(1, $onebet_s['e']) * 100); ?>%"></i><b><?php echo (int) $onebet_s['t']; ?></b></div>
			</div>
		</div>
	</section>
	<?php while (have_posts()) : the_post(); if (trim(get_the_content())) : ?>
		<section class="band"><div class="wrap narrow"><?php the_content(); ?></div></section>
	<?php endif; endwhile; ?>
</main>
<?php get_footer(); ?>
