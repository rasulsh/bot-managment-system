#!/usr/bin/env bash
# What a directory holds, as text that changes only when its content does. scripts/test-all.sh lists the checkout's analyzer/ before
# and after every suite (the row "analyzer/ in the checkout unchanged by the suites"): a suite keeps the analyzer's state in its own
# temporary directory, so any difference is a suite that wrote into the checkout. scripts/harness-selftest.sh tests it.
#   source "$ROOT/scripts/lib-treestate.sh"; tree_state DIR > LISTING
#
# One line per entry, paths relative to DIR, sorted:
#   - a file a release carries (tracked by git, or new and not git-ignored): path, type and the SHA-256 of its content, so every
#     edit shows, also one that keeps the size and the modification time;
#   - a git-ignored file (analyzer state: row store, daily totals, snapshot, markers, models; large on a real install, so it is
#     not read): path, type, size and modification time;
#   - a symbolic link: path, type and its target; a directory: path and type only.
# Left out: bytecode caches (__pycache__/ folders, *.pyc files) and the times and sizes of directories. The first compileall or
# import in a fresh checkout creates analyzer/__pycache__/, which changes the modification time of analyzer/ itself; listing that
# time failed the first full run in every fresh container (2026.12.11).
# Outside a git checkout (or when git refuses the directory) every file is listed by size and modification time.
# Needs bash 4+ (associative array), GNU find and sha256sum. No process substitution (it runs under restricted shells too).

tree_state() {
	local dir="$1" tmp p y s t l
	local -A shipped=()
	local hashed=()
	[ -d "$dir" ] || { echo "(no directory)"; return 0; }
	tmp="$(mktemp -d)" || return 1
	if git -C "$dir" ls-files -z --cached --others --exclude-standard -- . > "$tmp/git" 2>/dev/null; then
		while IFS= read -r -d '' p; do shipped["$p"]=1; done < "$tmp/git"
	fi
	find "$dir" -mindepth 1 \( -name __pycache__ -type d -prune \) -o -name '*.pyc' -o -printf '%P\0%y\0%s\0%T@\0%l\0' > "$tmp/find" 2>/dev/null
	while IFS= read -r -d '' p && IFS= read -r -d '' y && IFS= read -r -d '' s && IFS= read -r -d '' t && IFS= read -r -d '' l; do
		case "$y" in
			d) printf '%s d\n' "$p" ;;
			l) printf '%s l -> %s\n' "$p" "$l" ;;
			f) if [ -n "${shipped[$p]+x}" ]; then hashed+=("$p"); else printf '%s f %s bytes, modified %s (git-ignored)\n' "$p" "$s" "$t"; fi ;;
			*) printf '%s %s\n' "$p" "$y" ;;
		esac
	done < "$tmp/find" > "$tmp/lines"
	# One sha256sum for all of them ("<hash>  <path>", a leading backslash when the name has one or a newline) -> "<path> f sha256 <hash>".
	if [ "${#hashed[@]}" -gt 0 ]; then
		printf '%s\0' "${hashed[@]}" | (cd "$dir" && xargs -0 sha256sum --) 2> "$tmp/err" \
			| sed 's/^\\\{0,1\}\([0-9a-f]\{64\}\)  \(.*\)$/\2 f sha256 \1/' >> "$tmp/lines"
		sed 's/^/error: /' "$tmp/err" >> "$tmp/lines"
	fi
	LC_ALL=C sort "$tmp/lines"
	rm -rf "$tmp"
}
