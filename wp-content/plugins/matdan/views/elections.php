<?php
defined('ABSPATH') || exit;
use Matdan\{Elections, I18n, Shortcodes};
$list = Elections::all();
?>
<div class="md-app">
  <?php if (!$list) : ?><p class="md-empty"><?= esc_html(mt('No elections have been announced yet.')) ?></p><?php endif; ?>
  <div class="md-cards">
    <?php foreach ($list as $e) : $phase = Elections::phase($e); ?>
      <article class="md-card">
        <span class="md-badge md-badge--<?= esc_attr($phase) ?>"><?= esc_html(mt(ucfirst($phase))) ?></span>
        <h3><?= esc_html(I18n::pick($e, 'title')) ?></h3>
        <p><?= esc_html($e->description) ?></p>
        <p class="md-muted"><?= esc_html(I18n::when($e->starts_at)) ?><br><?= esc_html(I18n::when($e->ends_at)) ?></p>
        <a class="md-btn <?= $phase === 'open' ? 'md-btn--accent' : '' ?>" href="<?= esc_url($phase === 'open' ? Shortcodes::url('vote', ['election' => $e->id]) : Shortcodes::url('results', ['election' => $e->id])) ?>">
          <?= esc_html(mt($phase === 'open' ? 'Vote now' : ($phase === 'released' ? 'See results' : 'View candidates'))) ?></a>
      </article>
    <?php endforeach; ?>
  </div>
</div>
