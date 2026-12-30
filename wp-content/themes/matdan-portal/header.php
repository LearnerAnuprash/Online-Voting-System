<?php
defined('ABSPATH') || exit;
$voter = class_exists('Matdan\Auth') ? Matdan\Auth::voter() : null;
$lang = class_exists('Matdan\I18n') ? Matdan\I18n::lang() : 'en';
$phone = class_exists('Matdan\Settings') ? Matdan\Settings::get('phone') : '';
$email = class_exists('Matdan\Settings') ? Matdan\Settings::get('email') : '';
$here = get_permalink(get_queried_object_id());
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo('charset'); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<a class="skip" href="#main"><?= esc_html(portal_t('Skip to content')) ?></a>
<?php if (class_exists('Matdan\Settings') && Matdan\Settings::get('demo')) : ?>
  <div class="demo"><?= esc_html(portal_t('Demonstration system. Not an official election service. Do not enter real identity documents.')) ?></div>
<?php endif; ?>
<div class="topbar"><div class="wrap">
  <?php if ($phone) : ?><a class="contact" href="tel:<?= esc_attr($phone) ?>"><?= esc_html($phone) ?></a><?php endif; ?>
  <?php if ($email) : ?><a class="contact" href="mailto:<?= esc_attr($email) ?>"><?= esc_html($email) ?></a><?php endif; ?>
  <span class="contact"><?= esc_html(portal_t('One person, one vote')) ?></span>
  <div class="lang push">
    <?php foreach (['en' => 'Eng', 'ne' => 'ने'] as $code => $label) : ?>
      <a href="<?= esc_url(add_query_arg('lang', $code)) ?>" lang="<?= esc_attr($code) ?>" <?= $lang === $code ? 'aria-current="true"' : '' ?>><?= esc_html($label) ?></a>
    <?php endforeach; ?>
  </div>
</div></div>
<header class="site-head"><div class="wrap">
  <a class="brand" href="<?= esc_url(home_url('/')) ?>"><?php get_template_part('template-parts/logo'); ?>
    <span><small><?= esc_html(portal_name('authority')) ?></small><strong><?= esc_html(portal_name('portal')) ?></strong></span></a>
  <button class="menu-btn" aria-expanded="false" aria-controls="nav" onclick="const o=document.getElementById('nav').classList.toggle('is-open');this.setAttribute('aria-expanded',o)"><?= esc_html(portal_t('Menu')) ?></button>
  <nav class="nav" id="nav" aria-label="<?= esc_attr(portal_t('Menu')) ?>">
    <?php foreach (['elections' => 'Elections', 'results' => 'Results', 'verify' => 'Check a receipt'] as $view => $label) : $url = portal_url($view); ?>
      <a href="<?= esc_url($url) ?>" <?= $here === $url ? 'aria-current="page"' : '' ?>><?= esc_html(portal_t($label)) ?></a>
    <?php endforeach; ?>
    <a href="<?= esc_url(home_url('/#help')) ?>"><?= esc_html(portal_t('Help')) ?></a>
    <?php if ($voter) : ?>
      <a class="md-btn md-btn--primary" href="<?= esc_url(portal_url('dashboard')) ?>"><?= esc_html(portal_t('My voter account')) ?></a>
    <?php else : ?>
      <a class="md-btn" href="<?= esc_url(portal_url('login')) ?>"><?= esc_html(portal_t('Sign in')) ?></a>
      <a class="md-btn md-btn--primary" href="<?= esc_url(portal_url('register')) ?>"><?= esc_html(portal_t('Register')) ?></a>
    <?php endif; ?>
  </nav>
</div></header>
<?php if ($notices = get_posts(['numberposts' => 6])) : ?>
<div class="notices"><div class="wrap"><strong><?= esc_html(portal_t('Notices')) ?></strong><ul>
  <?php foreach ($notices as $n) : ?><li><a href="<?= esc_url(get_permalink($n)) ?>"><?= esc_html(portal_t(get_the_title($n))) ?></a></li><?php endforeach; ?>
</ul></div></div>
<?php endif; ?>
<main id="main">
