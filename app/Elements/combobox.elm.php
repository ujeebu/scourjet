<?php
/**
 * Branded editable combobox — a text input with a dropdown of suggestions
 * (focus or click the chevron to open; type to filter; arrows/Enter to pick).
 * Free text is always allowed, so it future-proofs against new/local models.
 * Behaviour is delegated in app.lyt.php (survives HTMX swaps).
 *
 * Params:
 *   $name     string         — input name
 *   $value    string         — current value
 *   $options  array<string>  — suggestion list
 *   $placeholder string
 *   $invalid  bool           — mark the input invalid (error border)
 *   $lazy     string         — optional URL: the suggestions are refreshed from it once the page has loaded
 *                                (HTMX, 5s timeout; on any failure the list rendered here stays)
 */
$name        = $name ?? '';
$value       = $value ?? '';
$options     = $options ?? [];
$placeholder = $placeholder ?? '';
$invalid     = !empty($invalid);
$lazy        = (string) ($lazy ?? '');
$h = fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<div class="sj-combo" data-combo>
  <input type="text" name="<?= $h($name) ?>" value="<?= $h($value) ?>" placeholder="<?= $h($placeholder) ?>" autocomplete="off" role="combobox" aria-expanded="false" class="sj-combo__field"<?= $invalid ? ' aria-invalid="true"' : '' ?>>
  <button type="button" class="sj-combo__chev" tabindex="-1" aria-label="Show suggestions" title="Show suggestions">▾</button>
  <div class="sj-combo__panel" role="listbox"<?= $lazy !== '' ? ' hx-get="' . $h($lazy) . '" hx-trigger="load" hx-swap="innerHTML" hx-request=\'{"timeout":5000}\'' : '' ?>>
    <?php include APP_VIEW_PATH . DIRECTORY_SEPARATOR . 'settings' . DIRECTORY_SEPARATOR . '_model_options.tpl.php' ?>
  </div>
</div>
