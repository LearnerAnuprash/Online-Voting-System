<?php defined('ABSPATH') || exit; ?>
<form class="md-form" data-api="register/documents" data-multipart novalidate>
  <h2><?= esc_html(mt('Upload your identity document')) ?></h2>
  <p class="md-lead"><?= esc_html(mt('All four corners must be visible and the text readable. Photos are encrypted and only seen by verification officers.')) ?></p>
  <fieldset class="md-choices">
    <legend><?= esc_html(mt('Document type')) ?></legend>
    <?php foreach (Matdan\Documents::TYPES as $key => $label) : ?>
      <label class="md-chip"><input type="radio" name="doc_type" value="<?= esc_attr($key) ?>" <?= checked($key, 'nid', false) ?>><span><?= esc_html(mt($label)) ?></span></label>
    <?php endforeach; ?>
  </fieldset>
  <div class="md-grid">
    <?php foreach (['front' => 'Front side (with photo)', 'back' => 'Back side'] as $side => $label) : ?>
      <label class="md-drop" data-side="<?= esc_attr($side) ?>">
        <input type="file" name="<?= esc_attr($side) ?>" accept="image/jpeg,image/png,image/webp">
        <img alt="" hidden>
        <span class="md-drop__text"><strong><?= esc_html(mt($label)) ?></strong><small><?= esc_html(mt('JPG, PNG or WebP, up to 6 MB')) ?></small></span>
      </label>
    <?php endforeach; ?>
  </div>
  <p class="md-error" role="alert" hidden></p>
  <button class="md-btn md-btn--primary"><?= esc_html(mt('Continue')) ?></button>
</form>
