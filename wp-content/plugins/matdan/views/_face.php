<?php defined('ABSPATH') || exit; /** @var string $after @var string $purpose */ ?>
<div class="md-face" data-face data-after="<?= esc_attr($after) ?>" data-purpose="<?= esc_attr($purpose ?? '') ?>">
  <h2><?= esc_html(mt('Verify your face')) ?></h2>
  <p class="md-lead"><?= esc_html(mt('Remove glasses, masks and hats, and face a light. You will be asked to make a few small movements.')) ?></p>
  <div class="md-face__stage">
    <video playsinline muted></video>
    <div class="md-face__oval" aria-hidden="true"></div>
  </div>
  <p class="md-face__prompt" aria-live="assertive"></p>
  <p class="md-face__hint" aria-live="polite"></p>
  <progress value="0" max="4" hidden></progress>
  <p class="md-error" role="alert" hidden></p>
  <button type="button" class="md-btn md-btn--primary" data-face-start><?= esc_html(mt('Start face check')) ?></button>
</div>
