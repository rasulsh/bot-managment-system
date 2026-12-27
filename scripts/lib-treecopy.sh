#!/usr/bin/env bash
# Copy a checkout into a test's temporary directory the way a release carries it: the tracked files and new files that are
# not git-ignored, with their edits, and nothing the .gitignore keeps out (analyzer state, models, data/, logs/, backups).
# So state left in a checkout by a real install or an earlier run can never change a test result.
# Sourced by the suites that run on a copy (panel-layout-test.sh, update-e2e.sh, data-migration-e2e.sh):
#   source "$ROOT/scripts/lib-treecopy.sh"; copy_tree "$ROOT" "$DEST" [EXCLUDED_PREFIX...]
# Outside a git checkout (an unpacked release, which carries no ignored files) it copies everything but .git.

# test_redis_port DIR: point the copy's guard/config.php at the Redis that scripts/test-all.sh started for this suite alone
# (GV_TEST_REDIS_PORT), with a roomier timeout, as other suites run beside it. Without that variable the copy keeps the default (6379).
test_redis_port() {
	[ -n "${GV_TEST_REDIS_PORT:-}" ] || return 0
	sed -i "s/^\(\t\t'port' *=> \)6379,/\1$GV_TEST_REDIS_PORT,/; s/^\(\t\t'timeout' *=> \)0\.05,/\10.5,/" "$1/guard/config.php"
	grep -q "=> $GV_TEST_REDIS_PORT," "$1/guard/config.php" || { echo "ERROR: could not set the Redis port in $1/guard/config.php" >&2; return 1; }
}

copy_tree() {
	local src="$1" dst="$2" prefix
	shift 2
	mkdir -p "$dst" || return 1
	if git -C "$src" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
		(
			cd "$src" || exit 1
			git ls-files -z --cached --others --exclude-standard | while IFS= read -r -d '' f; do
				for prefix in "$@"; do case "$f" in "$prefix"*) continue 2 ;; esac; done
				# a tracked file deleted in the working tree is not copied
				if [ -e "$f" ] || [ -L "$f" ]; then printf '%s\0' "$f"; fi
			done | tar --null --no-recursion -T - -cf -
		) | tar -xf - -C "$dst"
	else
		local ex=(--exclude=./.git)
		for prefix in "$@"; do ex+=("--exclude=./${prefix%/}"); done
		(cd "$src" && tar "${ex[@]}" -cf - .) | tar -xf - -C "$dst"
	fi
}
