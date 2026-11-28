<?php
/**
 * "You can leave this page" (region leave, #wb-leave, at the foot of the command center's feed): its words only while the
 * search plans or runs, when they are true. Otherwise the paragraph is there, empty and hidden, so the region an answer puts
 * back out of band always finds its place, and no text of the page says a search that ended keeps running (checkpoint B, c).
 *
 * Included by _state.tpl.php (region 'leave') in a scope of its own, with its $wb and $oob.
 */
$going = in_array((string) ($wb['status'] ?? ''), ['planning', 'running'], true);
?>
<p id="wb-leave" class="wb-leave hint"<?= $oob ?><?= $going ? '' : ' hidden' ?>><?= $going ? "You can leave this page. The search keeps running, and you'll see it in your notifications when it finishes or needs you." : '' ?></p>
