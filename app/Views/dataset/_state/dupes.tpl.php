<?php
/**
 * The line under the marks line when the look after the last pass found rows that may be duplicates (DuplicateCheck,
 * #wb-dupes): "2 rows may be duplicates · Review". Review opens Setup at Duplicates with the pairs, their merge and Dismiss
 * (details.js, view "duplicates"; _duplicates_preview). Hidden when there are none, and on the zero-results card.
 *
 * Included by _state.tpl.php (region 'dupes') in a scope of its own, with its $wb, $h and $oob.
 */
$n = (int) ($wb['dupes'] ?? 0);
$shown = $n > 0 && !$wb['zero'];
?>
<p id="wb-dupes" class="wb-marks wb-marks--undo wb-dupes" role="status"<?= $oob ?><?= $shown ? '' : ' hidden' ?>><?php if ($shown): ?><span><?= $h(number_format($n) . ($n === 1 ? ' row may be a duplicate' : ' rows may be duplicates')) ?></span><span aria-hidden="true"> · </span><a class="textbtn wb-marks__undo" href="#details=duplicates" data-details="duplicates">Review</a><?php endif ?></p>
