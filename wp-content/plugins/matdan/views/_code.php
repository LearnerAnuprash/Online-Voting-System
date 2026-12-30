<?php defined('ABSPATH') || exit; /** @var string $api */ ?>
<form class="md-form" data-api="<?= esc_attr($api) ?>" novalidate>
  <h2><?= esc_html(mt('Enter the code from your e-mail')) ?></h2>
  <p class="md-lead"><?= esc_html(mt('We sent a 6-digit code. It is valid for 10 minutes.')) ?></p>
  <label class="md-field md-field--code"><span><?= esc_html(mt('Verification code')) ?></span>
    <input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required></label>
  <p class="md-error" role="alert" hidden></p>
  <button class="md-btn md-btn--primary"><?= esc_html(mt('Verify')) ?></button>
  <button type="button" class="md-link" data-resend><?= esc_html(mt('Send a new code')) ?></button>
</form>
