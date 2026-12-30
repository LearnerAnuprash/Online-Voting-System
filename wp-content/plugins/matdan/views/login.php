<?php defined('ABSPATH') || exit; ?>
<div class="md-app md-app--narrow" data-flow>
  <div class="md-panel" data-step="details">
    <form class="md-form" data-api="login/start" novalidate>
      <h2><?= esc_html(mt('Sign in with your National ID')) ?></h2>
      <p class="md-lead"><?= esc_html(mt('You will also need your e-mail and a camera.')) ?></p>
      <label class="md-field"><span><?= esc_html(mt('National ID number (NID)')) ?></span>
        <input name="nid" inputmode="numeric" autocomplete="username" placeholder="00000000000" maxlength="16" required></label>
      <label class="md-field"><span><?= esc_html(mt('Password')) ?></span>
        <input name="password" type="password" autocomplete="current-password" required></label>
      <p class="md-error" role="alert" hidden></p>
      <button class="md-btn md-btn--primary"><?= esc_html(mt('Continue')) ?></button>
      <p class="md-alt"><a href="<?= esc_url(wp_lostpassword_url()) ?>"><?= esc_html(mt('Forgot password?')) ?></a> ·
        <a href="<?= esc_url(Matdan\Shortcodes::url('register')) ?>"><?= esc_html(mt('Register to vote')) ?></a></p>
    </form>
  </div>
  <div class="md-panel" data-step="code" hidden><?php $api = 'login/code'; include __DIR__ . '/_code.php'; ?></div>
  <div class="md-panel" data-step="face" hidden><?php $after = 'login/face'; include __DIR__ . '/_face.php'; ?></div>
  <div class="md-panel" data-step="done" hidden><p class="md-lead"><?= esc_html(mt('Signing you in…')) ?></p></div>
</div>
