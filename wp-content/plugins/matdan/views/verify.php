<?php defined('ABSPATH') || exit; ?>
<div class="md-app md-app--narrow">
  <div class="md-panel">
    <form class="md-form" data-receipt-check novalidate>
      <h2><?= esc_html(mt('Is my ballot in the box?')) ?></h2>
      <p class="md-lead"><?= esc_html(mt('Enter the receipt you got after voting. Your choice is never shown.')) ?></p>
      <label class="md-field"><span><?= esc_html(mt('Receipt code')) ?></span>
        <input name="receipt" autocomplete="off" spellcheck="false" placeholder="XXXXX-XXXXX-XXXXX-XXXXX" required></label>
      <p class="md-error" role="alert" hidden></p>
      <p class="md-ok" role="status" hidden></p>
      <button class="md-btn md-btn--primary"><?= esc_html(mt('Check')) ?></button>
    </form>
  </div>
</div>
