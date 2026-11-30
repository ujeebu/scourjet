#!/usr/bin/env bash
# Renders the email header logo (app/Static/img/email-logo.png): ScourJet's logo (the emblem and the
# wordmark, app/Static/img/brand/scourjet-logo.svg) and the "by ujeebu" lockup with Ujeebu's own logo
# (app/Static/img/ujeebu-logo.png), as one image, as the app's top bar shows them. On a white plate
# with rounded corners (padding 8px by 6px), not transparent, so a mail client's dark mode never
# leaves dark letters on a dark page; on the white card the plate does not show. At 2x for retina:
# 432x88 for a 216x44 slot (EmailBuilder::logo sets the same width and height). The logo is 24px
# tall in the slot, so the lockup fits its 200px. Email clients block SVG and relative URLs, so the
# mailer embeds this PNG inline (cid:sj-logo). Needs google-chrome.
set -eu
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PAGE="$(mktemp --suffix=.html)"
trap 'rm -f "${PAGE}"' EXIT
cat > "${PAGE}" <<HTML
<!doctype html><html><head><meta charset="utf-8"><style>
@font-face { font-family: "Manrope"; font-weight: 400 700; src: url("file://${ROOT}/app/Static/fonts/manrope-latin.woff2") format("woff2"); }
html, body { margin: 0; background: transparent; }
.plate { width: 216px; height: 44px; box-sizing: border-box; padding: 6px 8px; background: #ffffff; border-radius: 8px; }
.l { display: flex; align-items: center; height: 32px; width: 200px; padding-left: 1px; box-sizing: border-box; font-family: "Manrope", sans-serif; color: #0B0F19; }
.sj { display: block; flex: none; height: 24px; width: auto; }
.by { margin-left: 9px; font-size: 12px; font-weight: 500; color: #6B7280; line-height: 1; }
.uj { margin-left: 5px; height: 14px; width: auto; display: block; opacity: .85; }
</style></head><body><div class="plate"><div class="l"><img class="sj" src="file://${ROOT}/app/Static/img/brand/scourjet-logo.svg" alt=""><span class="by">by</span><img class="uj" src="file://${ROOT}/app/Static/img/ujeebu-logo.png" alt=""></div></div></body></html>
HTML
google-chrome --headless=new --no-sandbox --disable-gpu --hide-scrollbars --force-device-scale-factor=2 \
  --default-background-color=00000000 --allow-file-access-from-files --window-size=216,44 --virtual-time-budget=2000 \
  --screenshot="${ROOT}/app/Static/img/email-logo.png" "file://${PAGE}" >/dev/null 2>&1
echo "wrote app/Static/img/email-logo.png"
