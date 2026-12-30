<?php defined('ABSPATH') || exit; ?>
</main>
<footer class="site-foot"><div class="wrap">
  <div class="cols">
    <div><h2><?= esc_html(portal_name('authority')) ?></h2><p><?= esc_html(portal_name('portal')) ?></p></div>
    <div><h2><?= esc_html(portal_t('Voters')) ?></h2><ul>
      <?php foreach (['register' => 'Register to vote', 'login' => 'Sign in', 'verify' => 'Check a receipt'] as $v => $l) : ?><li><a href="<?= esc_url(portal_url($v)) ?>"><?= esc_html(portal_t($l)) ?></a></li><?php endforeach; ?></ul></div>
    <div><h2><?= esc_html(portal_t('Elections')) ?></h2><ul>
      <?php foreach (['elections' => 'All elections', 'results' => 'Results'] as $v => $l) : ?><li><a href="<?= esc_url(portal_url($v)) ?>"><?= esc_html(portal_t($l)) ?></a></li><?php endforeach; ?></ul></div>
  </div>
  <p class="legal">© <?= esc_html(wp_date('Y') . ' ' . portal_name('authority')) ?></p>
</div></footer>
<?php wp_footer(); ?>
</body>
</html>
