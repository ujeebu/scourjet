<?php
/**
 * The planning progress line: four marks, done steps filled, the current one marked.
 *
 * Available: $step ({label, n, of} from SearchCopy::planStep()).
 */
$label = htmlspecialchars('Step ' . (int) $step['n'] . ' of ' . (int) $step['of'] . ': ' . $step['label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<span class="steps" role="img" aria-label="<?= $label ?>"><?php for ($i = 1; $i <= (int) $step['of']; $i++): ?><i class="<?= $i < $step['n'] ? 'done' : ($i === (int) $step['n'] ? 'now' : '') ?>"></i><?php endfor ?></span>
