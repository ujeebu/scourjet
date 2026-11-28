<?php
/** The suggestions inside a combobox panel; also what the lazy model-list refresh returns. Vars: $options (list<string>). */
$h = fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<?php foreach ($options as $opt): ?>
  <div class="sj-combo__opt" role="option" data-val="<?= $h($opt) ?>"><?= $h($opt) ?></div>
<?php endforeach ?>
<div class="sj-combo__empty" hidden>No matches. Press Enter to use what you typed.</div>
