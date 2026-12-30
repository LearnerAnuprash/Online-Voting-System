<?php defined('ABSPATH') || exit; ?>
<div class="md-app" data-flow>
  <ol class="md-steps">
    <?php foreach (['details' => 'Your details', 'code' => 'E-mail', 'documents' => 'Document', 'face' => 'Face', 'done' => 'Review'] as $k => $l) : ?>
      <li data-for="<?= esc_attr($k) ?>"><?= esc_html(mt($l)) ?></li>
    <?php endforeach; ?>
  </ol>
  <div class="md-panel" data-step="details">
    <form class="md-form" data-api="register/start" novalidate>
      <h2><?= esc_html(mt('Your details')) ?></h2>
      <p class="md-lead"><?= esc_html(mt('Enter them exactly as printed on your National ID card.')) ?></p>
      <div class="md-grid">
        <label class="md-field"><span><?= esc_html(mt('National ID number (NID)')) ?></span>
          <input name="nid" inputmode="numeric" autocomplete="off" placeholder="00000000000" maxlength="16" required></label>
        <label class="md-field"><span><?= esc_html(mt('Date of birth (AD)')) ?></span>
          <input name="dob" type="date" min="1900-01-01" max="<?= esc_attr(wp_date('Y-m-d')) ?>" required></label>
        <?php if (!Matdan\Settings::get('require_roll')) : ?>
          <label class="md-field"><span><?= esc_html(mt('Full name')) ?></span><input name="name" autocomplete="name" required></label>
        <?php endif; ?>
        <label class="md-field"><span><?= esc_html(mt('E-mail')) ?></span>
          <input name="email" type="email" autocomplete="email" required></label>
        <label class="md-field"><span><?= esc_html(mt('Mobile number')) ?></span>
          <input name="mobile" type="tel" inputmode="tel" autocomplete="tel" placeholder="98XXXXXXXX" required></label>
        <label class="md-field"><span><?= esc_html(mt('Create a password')) ?></span>
          <input name="password" type="password" autocomplete="new-password" minlength="10" required>
          <small><?= esc_html(mt('At least 10 characters')) ?></small></label>
      </div>
      <label class="md-check"><input type="checkbox" name="consent" value="1" required>
        <span><?= esc_html(mt('I agree that my identity documents and face data are processed only to verify my right to vote.')) ?></span></label>
      <p class="md-error" role="alert" hidden></p>
      <button class="md-btn md-btn--primary"><?= esc_html(mt('Continue')) ?></button>
      <p class="md-alt"><?= esc_html(mt('Already registered?')) ?> <a href="<?= esc_url(Matdan\Shortcodes::url('login')) ?>"><?= esc_html(mt('Sign in')) ?></a></p>
    </form>
  </div>
  <div class="md-panel" data-step="code" hidden><?php $api = 'register/email'; include __DIR__ . '/_code.php'; ?></div>
  <div class="md-panel" data-step="documents" hidden><?php include __DIR__ . '/_documents.php'; ?></div>
  <div class="md-panel" data-step="face" hidden><?php $after = 'register/submit'; include __DIR__ . '/_face.php'; ?></div>
  <div class="md-panel md-done" data-step="done" hidden>
    <div class="md-tick" aria-hidden="true">✓</div>
    <h2><?= esc_html(mt('Application submitted')) ?></h2>
    <p class="md-lead"><?= esc_html(mt('A verification officer will compare your document, face and voter roll entry. You will get an e-mail with the decision.')) ?></p>
    <a class="md-btn md-btn--primary" href="<?= esc_url(Matdan\Shortcodes::url('login')) ?>"><?= esc_html(mt('Sign in to see your status')) ?></a>
  </div>
</div>
