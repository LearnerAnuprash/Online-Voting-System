<?php
defined('ABSPATH') || exit;
use Matdan\{Auth, Elections, I18n, Shortcodes, Voting};
$voter = Auth::voter();
$e = Elections::find(absint($_GET['election'] ?? 0));
if (!$voter || !$e || $e->status === 'draft') {
    echo '<p class="md-empty">' . esc_html(mt('Election not found.')) . '</p>';
    return;
}
$contests = Elections::contests((int) $e->id, $voter->constituency);
$why = Voting::blocked($e, $voter) ?? ($contests ? null : mt('There are no contests for your constituency.'));
?>
<div class="md-app" data-flow>
  <h2 class="md-title"><?= esc_html(I18n::pick($e, 'title')) ?></h2>
  <?php if ($why) : ?>
    <div class="md-panel"><p class="md-lead"><?= esc_html($why) ?></p>
      <a class="md-btn" href="<?= esc_url(Shortcodes::url('dashboard')) ?>"><?= esc_html(mt('Back to my account')) ?></a></div>
  <?php else : $fresh = Auth::faceIsFresh(); ?>
    <div class="md-panel" data-step="face" <?= $fresh ? 'hidden' : '' ?>><?php $after = 'vote/face'; $purpose = 'vote'; include __DIR__ . '/_face.php'; ?></div>
    <form data-ballot="<?= (int) $e->id ?>" data-step="ballot" <?= $fresh ? '' : 'hidden' ?>>
      <p class="md-note"><?= esc_html(mt('You can vote only once. Your vote cannot be changed after you confirm it. It is stored without your name.')) ?></p>
      <?php foreach ($contests as $c) : ?>
        <fieldset class="md-panel md-contest" data-contest="<?= (int) $c->id ?>">
          <legend><?= esc_html(I18n::pick($c, 'title')) ?></legend>
          <?php foreach ($c->candidates as $x) : ?>
            <label class="md-candidate">
              <input type="radio" name="c<?= (int) $c->id ?>" value="<?= (int) $x->id ?>">
              <span class="md-symbol"><?= Shortcodes::symbol($x) // escaped in symbol() ?></span>
              <span><strong><?= esc_html(I18n::pick($x, 'name')) ?></strong><small><?= esc_html($x->party ?: mt('Independent')) ?></small></span>
            </label>
          <?php endforeach; ?>
          <label class="md-candidate md-candidate--blank">
            <input type="radio" name="c<?= (int) $c->id ?>" value="">
            <span class="md-symbol"><span aria-hidden="true">○</span></span>
            <span><strong><?= esc_html(mt('Blank vote')) ?></strong><small><?= esc_html(mt('None of these candidates')) ?></small></span>
          </label>
        </fieldset>
      <?php endforeach; ?>
      <p class="md-error" role="alert" hidden></p>
      <button class="md-btn md-btn--accent"><?= esc_html(mt('Review my vote')) ?></button>
    </form>
    <dialog class="md-dialog">
      <h2><?= esc_html(mt('Confirm your vote')) ?></h2>
      <dl data-summary></dl>
      <p class="md-lead"><?= esc_html(mt('This is final and cannot be undone.')) ?></p>
      <p class="md-error" role="alert" hidden></p>
      <div class="md-row">
        <button type="button" class="md-btn" data-cancel><?= esc_html(mt('Go back')) ?></button>
        <button type="button" class="md-btn md-btn--accent" data-cast><?= esc_html(mt('Cast my vote')) ?></button>
      </div>
    </dialog>
    <div class="md-panel md-done" data-step="done" hidden>
      <div class="md-tick" aria-hidden="true">✓</div>
      <h2><?= esc_html(mt('Your vote is in the ballot box')) ?></h2>
      <p class="md-lead"><?= esc_html(mt('Save this receipt. It proves your ballot is stored without showing your choice. It is not shown again.')) ?></p>
      <output class="md-receipt" data-receipt></output>
      <div class="md-row md-row--center">
        <button type="button" class="md-btn" data-copy><?= esc_html(mt('Copy')) ?></button>
        <button type="button" class="md-btn" onclick="print()"><?= esc_html(mt('Print')) ?></button>
        <a class="md-btn md-btn--primary" href="<?= esc_url(Shortcodes::url('dashboard')) ?>"><?= esc_html(mt('Back to my account')) ?></a>
      </div>
    </div>
  <?php endif; ?>
</div>
