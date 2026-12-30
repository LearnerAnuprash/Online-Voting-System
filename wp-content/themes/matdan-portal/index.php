<?php get_header(); ?>
<div class="page-head"><div class="wrap"><h1><?= esc_html(is_404() ? portal_t('Page not found') : portal_t('Notices')) ?></h1></div></div>
<div class="wrap md-cards">
<?php while (have_posts()) : the_post(); ?>
  <article class="md-card"><h2><a href="<?php the_permalink(); ?>"><?= esc_html(portal_t(get_the_title())) ?></a></h2><?php the_excerpt(); ?></article>
<?php endwhile; ?>
</div>
<div class="wrap"><?php the_posts_pagination(); ?></div>
<?php get_footer();
