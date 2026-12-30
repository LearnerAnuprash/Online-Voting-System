<?php
defined('ABSPATH') || exit;
use Matdan\{Elections, I18n, Shortcodes};
$e = Elections::find(absint($_GET['election'] ?? 0));
if (!$e || $e->status === 'draft') {
    $done = array_filter(Elections::all(), static fn ($x) => $x->status === 'released');
    if (!$done) {
        echo '<p class="md-empty">' . esc_html(mt('No results have been released yet.')) . '</p>';
        return;
    }
    echo '<div class="md-app md-cards">';
    foreach ($done as $x) {
        echo '<article class="md-card"><h3>' . esc_html(I18n::pick($x, 'title')) . '</h3><a class="md-btn" href="'
            . esc_url(Shortcodes::url('results', ['election' => $x->id])) . '">' . esc_html(mt('See results')) . '</a></article>';
    }
    echo '</div>';
    return;
}
$released = $e->status === 'released';
?>
<div class="md-app">
  <h2 class="md-title"><?= esc_html(I18n::pick($e, 'title')) ?></h2>
  <p class="md-lead"><?= esc_html($released
      ? mt('%s ballots counted', I18n::number((int) $e->ballots_counted))
      : mt('Votes stay sealed until voting ends. Results appear here after they are released.')) ?></p>
  <?php foreach (Elections::contests((int) $e->id) as $c) :
    $rows = $c->candidates;
    if ($released) { usort($rows, static fn ($a, $b) => (int) $b->votes <=> (int) $a->votes); }
    $sum = array_sum(array_map(static fn ($x) => (int) $x->votes, $rows)) + (int) $c->blank_votes;
    $tie = $released && count($rows) > 1 && $rows[0]->votes === $rows[1]->votes; ?>
    <section class="md-panel md-contest">
      <h3><?= esc_html(I18n::pick($c, 'title')) ?></h3>
      <p class="md-muted"><?= esc_html($c->constituency ?: mt('All constituencies')) ?></p>
      <?php foreach ($rows as $i => $x) : $pct = $sum ? round($x->votes * 100 / $sum, 1) : 0; ?>
        <div class="md-result">
          <span class="md-symbol"><?= Shortcodes::symbol($x) // escaped in symbol() ?></span>
          <div>
            <strong><?= esc_html(I18n::pick($x, 'name')) ?></strong>
            <?php if ($released && !$tie && $i === 0 && $x->votes > 0) : ?><span class="md-badge md-badge--open"><?= esc_html(mt('Leading')) ?></span><?php endif; ?>
            <small><?= esc_html($x->party ?: mt('Independent')) ?></small>
            <?php if ($released) : ?><div class="md-bar" aria-hidden="true"><i style="width:<?= esc_attr((string) $pct) ?>%"></i></div><?php endif; ?>
          </div>
          <?php if ($released) : ?><b><?= esc_html(I18n::number((int) $x->votes)) ?><small><?= esc_html((string) $pct) ?>%</small></b><?php endif; ?>
        </div>
      <?php endforeach; ?>
      <?php if ($released) : ?><p class="md-muted"><?= esc_html(mt('Blank vote')) ?>: <?= esc_html(I18n::number((int) $c->blank_votes)) ?></p><?php endif; ?>
    </section>
  <?php endforeach; ?>
</div>
