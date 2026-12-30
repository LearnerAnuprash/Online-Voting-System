<?php get_header(); while (have_posts()) : the_post(); ?>
<div class="page-head"><div class="wrap"><h1><?= esc_html(portal_t(get_the_title())) ?></h1></div></div>
<article class="wrap"><div class="prose"><p class="md-muted"><?= esc_html(get_the_date()) ?></p><?php the_content(); ?></div></article>
<?php endwhile; get_footer();
