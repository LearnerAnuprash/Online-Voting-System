<?php
get_header();
$ready = class_exists('Matdan\Voters');
$cache = $ready ? get_transient('matdan_home_stats') : null;
if ($ready && !$cache) { // cached so the home page stays cheap under load
    $all = Matdan\Elections::all();
    $cache = [Matdan\Voters::counts()['approved'], count(array_filter($all, static fn ($e) => Matdan\Elections::phase($e) === 'open')),
        count(array_filter($all, static fn ($e) => Matdan\Elections::phase($e) === 'upcoming')), count(array_filter($all, static fn ($e) => $e->status === 'released'))];
    set_transient('matdan_home_stats', $cache, 60);
}
$t = static fn (string $s) => esc_html(portal_t($s));
?>
<section class="hero"><div class="wrap">
  <div>
    <h1><?= $t('Your vote,') ?> <em><?= $t('verified and secret') ?></em></h1>
    <p><?= $t('Register with your National ID, confirm it is you with a face check, and vote once in each election from anywhere.') ?></p>
    <div class="quick"><h2><?= $t('What would you like to do?') ?></h2><div>
      <a class="md-btn md-btn--accent" href="<?= esc_url(portal_url('login')) ?>"><?= $t('Vote now') ?></a>
      <a class="md-btn md-btn--primary" href="<?= esc_url(portal_url('register')) ?>"><?= $t('Register to vote') ?></a>
      <a class="md-btn" href="<?= esc_url(portal_url('verify')) ?>"><?= $t('Check a receipt') ?></a>
    </div></div>
  </div>
  <?php get_template_part('template-parts/hero-art'); ?>
</div></section>
<?php if ($ready) : ?>
<div class="wrap stats">
  <?php foreach (['Approved voters', 'Open elections', 'Upcoming elections', 'Results released'] as $i => $label) : ?>
    <div class="stat"><b><?= esc_html(Matdan\I18n::number((int) $cache[$i])) ?></b><span><?= $t($label) ?></span></div>
  <?php endforeach; ?>
</div>
<section class="section wrap"><h2 class="h2"><?= $t('Current') ?> <em><?= $t('elections') ?></em></h2><?= do_shortcode('[matdan_elections]') ?></section>
<?php endif; ?>
<section class="section wrap"><h2 class="h2"><?= $t('How to') ?> <em><?= $t('vote online') ?></em></h2>
  <ol class="how">
    <?php foreach (['Register' => 'Enter your National ID, confirm your e-mail and upload your document.', 'Verify your face' => 'Follow a few movements on camera so we know it is really you.',
        'Get approved' => 'An officer compares your document, face and voter roll entry.', 'Vote once' => 'Sign in, choose, confirm and keep your receipt.'] as $h => $p) : ?>
      <li><strong><?= $t($h) ?></strong><?= $t($p) ?></li>
    <?php endforeach; ?>
  </ol></section>
<section class="section wrap faq" id="help"><h2 class="h2"><?= $t('Common') ?> <em><?= $t('questions') ?></em></h2>
  <?php foreach ([
      'Can anyone see who I voted for?' => 'No. Your ballot is sealed before it is saved, and it is stored without your name, your number or the time.',
      'Can I change my vote?' => 'No. You vote once in each election and it is final.',
      'Why was my registration returned?' => 'Sign in to read the reason. Usually the photo was unclear. You can submit it again.',
      'What does the receipt prove?' => 'It shows that your ballot is in the box. It never shows your choice.',
  ] as $q => $a) : ?><details><summary><?= $t($q) ?></summary><p><?= $t($a) ?></p></details><?php endforeach; ?>
</section>
<?php get_footer();
