#!/usr/bin/env bash
# Run tests/assistant-a11y.html in headless Chrome and require #result to start
# with PASS. The page checks the assistant live region, the duplicate-submit
# guard, focus retention, and the search modal focus restore.
#
# The page loads its scripts from ../assets/js, so the script serves a temp
# copy of the repo files over http on 127.0.0.1 and dumps the DOM after the
# page script ran.
#
# EXIT: 0 PASS. 1 the page reports FAIL, or the plant did not apply.
# 2 COULD NOT MEASURE (no browser, no python3, no server, no #result element,
# or #result still reads PENDING). Exit 2 is never a pass.
#
# Env:
#   ASSISTANT_A11Y_CHROME      path to a Chrome or Chromium binary (default: search)
#   ASSISTANT_A11Y_NO_SANDBOX  set to 1 to pass --no-sandbox (CI runners need it)
#   ASSISTANT_A11Y_PLANT       file:from=>to. Replace the first `from` with `to` in a
#                              temp copy of the file and test the copy. Proves the
#                              gate fails without editing the tree. Example:
#                              'assets/js/assistant-stream.js:if (sending) {=>if (false) {'

set -u
set -o pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cannot() { echo "assistant-a11y: COULD NOT MEASURE: $*" >&2; exit 2; }

chrome="${ASSISTANT_A11Y_CHROME:-}"
if [ -z "$chrome" ]; then
	for c in google-chrome google-chrome-stable chromium chromium-browser \
		"/Applications/Google Chrome.app/Contents/MacOS/Google Chrome"; do
		if command -v "$c" >/dev/null 2>&1 || [ -x "$c" ]; then
			chrome="$c"
			break
		fi
	done
fi
[ -n "$chrome" ] || cannot "no Chrome or Chromium binary found"
command -v python3 >/dev/null 2>&1 || cannot "missing tool 'python3'"

scratch="$(mktemp -d "${TMPDIR:-/tmp}/assistant-a11y.XXXXXX")" || cannot "mktemp failed"
server=""
browser=""
cleanup() {
	[ -n "$browser" ] && kill "$browser" 2>/dev/null
	[ -n "$server" ] && kill "$server" 2>/dev/null
	wait 2>/dev/null
	rm -rf -- "$scratch"
}
trap cleanup EXIT

mkdir -p "$scratch/site/tests" || cannot "cannot create the scratch tree"
cp -R "$ROOT/assets" "$scratch/site/assets" || cannot "cannot copy assets"
cp "$ROOT/tests/assistant-a11y.html" "$scratch/site/tests/" || cannot "cannot copy the page"

if [ -n "${ASSISTANT_A11Y_PLANT:-}" ]; then
	plant="$ASSISTANT_A11Y_PLANT"
	file="${plant%%:*}"
	edit="${plant#*:}"
	from="${edit%%=>*}"
	to="${edit#*=>}"
	target="$scratch/site/$file"
	[ -f "$target" ] || { echo "assistant-a11y: plant target $file is not in the tree" >&2; exit 1; }
	# python3, not bash substitution: bash 3.2 mangles quotes in ${x/"$a"/"$b"}.
	python3 -I -c '
import sys
path, old, new = sys.argv[1:4]
text = open(path).read()
if old not in text:
    sys.exit(1)
open(path, "w").write(text.replace(old, new, 1))
' "$target" "$from" "$to" || { echo "assistant-a11y: plant text not found in $file" >&2; exit 1; }
	echo "assistant-a11y: planted a change in $file"
fi

port="${ASSISTANT_A11Y_PORT:-$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1])')}" \
	|| cannot "no free port"
python3 -m http.server "$port" --bind 127.0.0.1 --directory "$scratch/site" >"$scratch/server.log" 2>&1 &
server=$!
for _ in $(seq 1 50); do
	if python3 -c "import urllib.request; urllib.request.urlopen('http://127.0.0.1:$port/tests/assistant-a11y.html', timeout=2)" 2>/dev/null; then
		break
	fi
	sleep 0.2
done

# Chrome can stay alive after it prints the DOM (seen on macOS when the page
# fails), so run it in the background, wait for the closing tag, then kill it.
"$chrome" --headless=new --disable-gpu ${ASSISTANT_A11Y_NO_SANDBOX:+--no-sandbox} --no-first-run \
	--user-data-dir="$scratch/profile" --virtual-time-budget=10000 \
	--dump-dom "http://127.0.0.1:$port/tests/assistant-a11y.html" \
	>"$scratch/dom.html" 2>"$scratch/chrome.log" &
browser=$!
for _ in $(seq 1 360); do
	grep -q '</html>' "$scratch/dom.html" 2>/dev/null && break
	kill -0 "$browser" 2>/dev/null || break
	sleep 0.5
done
kill "$browser" 2>/dev/null
dom="$(cat "$scratch/dom.html")"

result="$(printf '%s' "$dom" | tr '\n' ' ' | sed -n 's/.*<output id="result">\([^<]*\)<\/output>.*/\1/p')"
[ -n "$result" ] || { tail -3 "$scratch/chrome.log" >&2; cannot "no #result element in the dumped DOM"; }
case "$result" in
	PASS*) echo "assistant-a11y: $result"; exit 0 ;;
	PENDING*) cannot "the page never finished (#result reads PENDING)" ;;
	*) echo "assistant-a11y: $result" >&2; exit 1 ;;
esac
