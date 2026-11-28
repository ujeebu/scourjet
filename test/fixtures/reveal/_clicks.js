/* Fixture helper: records every click a test page must not receive. */
function sjMark(id) { var b = document.body; b.setAttribute('data-clicked', (b.getAttribute('data-clicked') || '') + ' ' + id); }
