<?php
defined('ABSPATH') || exit;
use Matdan\{Auth, Elections, I18n, Shortcodes, Voters, Voting};
if (!$voter = Auth::voter()) { return; }
$text = [
    'pending' => ['Waiting for review', 'An officer is checking your document and photo. You will get an e-mail with the decision.'],
    'approved' => ['Approved voter', 'You can vote once in each open election.'],
    'rejected' => ['Correction needed', 'Read the reason, then submit your document and face check again.'],
    'suspended' => ['Suspended', 'Contact the election office.'],
][$voter->status];
?>
<div class="md-app">
  <section class="md-panel md-status md-status--<?= esc_attr($voter->status) ?>">
    <div>
      <span class="md-badge"><?= esc_html(mt($text[0])) ?></span>
      <h2><?= esc_html($voter->full_name) ?></h2>
      <p class="md-lead"><?= esc_html(mt($text[1])) ?></p>
      <?php if ($voter->status === 'rejected' && $voter->review_note) : ?>
        <p class="md-note"><strong><?= esc_html(mt('Reason')) ?>:</strong> <?= esc_html($voter->review_note) ?></p>
      <?php endif; ?>
    </div>
    <dl>
      <dt><?= esc_html(mt('National ID')) ?></dt><dd><?= esc_html(Voters::maskedNid($voter)) ?></dd>
      <dt><?= esc_html(mt('Constituency')) ?></dt><dd><?= esc_html($voter->constituency ?: '—') ?></dd>
    </dl>
    <button type="button" class="md-btn" data-logout><?= esc_html(mt('Sign out')) ?></button>
  </section>

  <?php if ($voter->status === 'rejected') : ?>
    <div data-flow>
      <div class="md-panel" data-step="details">
        <form class="md-form" data-api="resubmit/start"><p class="md-error" role="alert" hidden></p>
          <button class="md-btn md-btn--primary"><?= esc_html(mt('Submit documents again')) ?></button></form>
      </div>
      <div class="md-panel" data-step="documents" hidden><?php include __DIR__ . '/_documents.php'; ?></div>
      <div class="md-panel" data-step="face" hidden><?php $after = 'register/submit'; include __DIR__ . '/_face.php'; ?></div>
      <div class="md-panel md-done" data-step="done" hidden><div class="md-tick" aria-hidden="true">✓</div><h2><?= esc_html(mt('Application submitted')) ?></h2></div>
    </div>
  <?php endif; ?>

  <?php if ($voter->status === 'approved') : ?>
    <h2 class="md-title"><?= esc_html(mt('Your elections')) ?></h2>
    <div class="md-cards">
      <?php $any = false; foreach (Elections::all() as $e) :
        $phase = Elections::phase($e);
        if (!Elections::contests((int) $e->id, $voter->constituency)) { continue; }
        $any = true; $voted = Voting::hasVoted((int) $e->id, (int) $voter->id); $why = Voting::blocked($e, $voter); ?>
        <article class="md-card">
          <span class="md-badge md-badge--<?= esc_attr($phase) ?>"><?= esc_html(mt(ucfirst($phase))) ?></span>
          <h3><?= esc_html(I18n::pick($e, 'title')) ?></h3>
          <p><?= esc_html(mt('Ends')) ?>: <?= esc_html(I18n::when($e->ends_at)) ?></p>
          <?php if ($phase === 'released') : ?>
            <a class="md-btn" href="<?= esc_url(Shortcodes::url('results', ['election' => $e->id])) ?>"><?= esc_html(mt('See results')) ?></a>
          <?php elseif ($voted) : ?>
            <p class="md-voted">✓ <?= esc_html(mt('You have voted')) ?></p>
          <?php elseif ($why) : ?>
            <p class="md-muted"><?= esc_html($why) ?></p>
          <?php else : ?>
            <a class="md-btn md-btn--accent" href="<?= esc_url(Shortcodes::url('vote', ['election' => $e->id])) ?>"><?= esc_html(mt('Vote now')) ?></a>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
    </div>
    <?php if (!$any) : ?><p class="md-empty"><?= esc_html(mt('There are no elections for your constituency yet.')) ?></p><?php endif; ?>
  <?php endif; ?>
</div>
