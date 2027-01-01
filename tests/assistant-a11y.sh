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
# macOS: Chrome clones its app bundle into
# $(dirname "$(getconf DARWIN_USER_TEMP_DIR)")/X/com.google.Chrome.code_sign_clone
# at launch and removes the clone at exit (a helper process removes it after a
# signal stop, within a few seconds). This script waits for its own Chrome to
# exit before it removes the profile, then waits for the clone that its own
# launch created to go. If a clone stays with no process holding it, it removes
# only that clone. It never removes a clone it did not create and never kills
# Chrome by name.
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
	for c in chrome-headless-shell google-chrome google-chrome-stable chromium chromium-browser \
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
browser_gone=1
before_list="$scratch.before"
after_list="$scratch.after"

# The macOS code-sign clone dir (empty on other systems).
clone_dir=""
if [ "$(uname -s)" = "Darwin" ]; then
	darwin_tmp="$(getconf DARWIN_USER_TEMP_DIR 2>/dev/null)" || darwin_tmp=""
	[ -n "$darwin_tmp" ] && clone_dir="$(dirname "$darwin_tmp")/X/com.google.Chrome.code_sign_clone"
fi
list_clones() {
	[ -n "$clone_dir" ] && [ -d "$clone_dir" ] && find "$clone_dir" -mindepth 1 -maxdepth 1 -name 'code_sign_clone.*' -exec basename {} \; 2>/dev/null | sort
	return 0
}

# Wait up to $2 half-seconds for pid $1 to exit. 0 = gone.
wait_gone() {
	local n=0
	while kill -0 "$1" 2>/dev/null; do
		n=$((n + 1))
		[ "$n" -gt "$2" ] && return 1
		sleep 0.5
	done
	return 0
}

# End our own Chrome by pid only. Let it exit by itself first, then SIGTERM,
# then SIGKILL. Sets browser_gone=0 only when the pid is still alive after that.
stop_browser() {
	[ -n "$browser" ] || return 0
	if kill -0 "$browser" 2>/dev/null; then
		wait_gone "$browser" 6 || {
			kill "$browser" 2>/dev/null
			wait_gone "$browser" 20 || {
				kill -KILL "$browser" 2>/dev/null
				wait_gone "$browser" 10
			}
		}
	fi
	if kill -0 "$browser" 2>/dev/null; then
		browser_gone=0
	else
		wait "$browser" 2>/dev/null
		browser_gone=1
	fi
	return 0
}

# Remove only a clone that appeared between our listing and now, and only when
# our own Chrome pid is gone, no other Chrome main process of this user is
# running (Chrome makes its clone lazily, so a second Chrome can add one during
# our run and its clone cannot be told from ours), and no process still names it
# (the helper `--unique-temp-dir-suffix=<suffix>` removes it by itself after a
# signal stop). Otherwise the clone is left for the fleet-chezmoi tmp-reaper.
# shellcheck disable=SC2329 # invoked by cleanup
reap_own_clones() {
	[ -n "$clone_dir" ] || return 0
	[ -f "$before_list" ] || return 0
	local name suffix n
	list_clones >"$after_list"
	[ -s "$after_list" ] || return 0
	if [ "$browser_gone" != 1 ]; then
		echo "assistant-a11y: Chrome pid $browser is alive; left any new Chrome clone for the tmp-reaper" >&2
		return 0
	fi
	if pgrep -u "$(id -u)" -f 'Google Chrome.app/Contents/MacOS/Google Chrome( |$)' >/dev/null 2>&1; then
		echo "assistant-a11y: another Chrome of this user is running; left any new Chrome clone for the tmp-reaper" >&2
		return 0
	fi
	for name in $(comm -13 "$before_list" "$after_list"); do
		case "$name" in code_sign_clone.?*) ;; *) continue ;; esac
		suffix="${name#code_sign_clone.}"
		n=0
		while [ -d "$clone_dir/$name" ] && [ "$n" -le 30 ]; do
			pgrep -f "unique-temp-dir-suffix=$suffix" >/dev/null 2>&1 || break
			n=$((n + 1))
			sleep 0.5
		done
		if [ -d "$clone_dir/$name" ] && ! pgrep -f "unique-temp-dir-suffix=$suffix" >/dev/null 2>&1; then
			rm -rf -- "${clone_dir:?}/${name:?}"
			echo "assistant-a11y: removed the leaked Chrome clone $name that this run created" >&2
		fi
	done
	return 0
}

# shellcheck disable=SC2329 # invoked by the EXIT trap
cleanup() {
	stop_browser
	[ -n "$server" ] && kill "$server" 2>/dev/null
	wait "$server" 2>/dev/null
	reap_own_clones
	if [ "$browser_gone" = 1 ]; then
		rm -rf -- "${scratch:?}"
	else
		echo "assistant-a11y: Chrome pid $browser did not exit; left $scratch in place" >&2
	fi
	rm -f -- "$before_list" "$after_list"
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
# fails), so run it in the background, wait for the closing tag, then stop it.
list_clones >"$before_list"
"$chrome" --headless=new --use-mock-keychain --password-store=basic --disable-gpu \
	${ASSISTANT_A11Y_NO_SANDBOX:+--no-sandbox} --no-first-run \
	--user-data-dir="$scratch/profile" --virtual-time-budget=10000 \
	--dump-dom "http://127.0.0.1:$port/tests/assistant-a11y.html" \
	>"$scratch/dom.html" 2>"$scratch/chrome.log" &
browser=$!
for _ in $(seq 1 360); do
	grep -q '</html>' "$scratch/dom.html" 2>/dev/null && break
	kill -0 "$browser" 2>/dev/null || break
	sleep 0.5
done
stop_browser
dom="$(cat "$scratch/dom.html")"

result="$(printf '%s' "$dom" | tr '\n' ' ' | sed -n 's/.*<output id="result">\([^<]*\)<\/output>.*/\1/p')"
[ -n "$result" ] || { tail -3 "$scratch/chrome.log" >&2; cannot "no #result element in the dumped DOM"; }
case "$result" in
	PASS*) echo "assistant-a11y: $result"; exit 0 ;;
	PENDING*) cannot "the page never finished (#result reads PENDING)" ;;
	*) echo "assistant-a11y: $result" >&2; exit 1 ;;
esac
