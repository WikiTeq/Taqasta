#!/usr/bin/env bash
# Check the Semantic MediaWiki pin against the facts run_autoupdate relies on.
# A version bump in values.yml fails here until the runner matches that version.
set -euo pipefail

root=$(cd "$(dirname "$0")/../.." && pwd)
values="$root/values.yml"
runner="$root/_sources/scripts/run-maintenance-scripts.sh"
runner_php="$root/_sources/taqasta/runSmwRebuildElasticIndex.php"

version=$(awk '
	$0 ~ /name: mediawiki\/semantic-media-wiki/ { found = 1; next }
	found && $1 == "version:" {
		gsub(/["'\'']/, "", $2)
		print $2
		exit
	}
' "$values")

if [ -z "$version" ]; then
	echo "mediawiki/semantic-media-wiki version not found in values.yml" >&2
	exit 1
fi

src=$(mktemp -d)
trap 'rm -rf "$src"' EXIT

echo "Checking SMW $version maintenance assumptions"
git -c advice.detachedHead=false clone --depth 1 --branch "$version" \
	https://github.com/SemanticMediaWiki/SemanticMediaWiki.git \
	"$src/SemanticMediaWiki" >&2

smw="$src/SemanticMediaWiki"

case_block=$(awk '
	/Run incomplete SemanticMediawiki setup tasks/ { on = 1 }
	on && /### CirrusSearch/ { exit }
	on { print }
' "$runner")

if [ -z "$case_block" ]; then
	echo "SMW setup-task case not found in run-maintenance-scripts.sh" >&2
	exit 1
fi

mapfile -t task_names < <(printf '%s\n' "$case_block" | grep -oE 'smw-[a-z0-9-]+' | sort -u)
mapfile -t script_paths < <(printf '%s\n' "$case_block" | grep -oE 'extensions/SemanticMediaWiki/maintenance/[A-Za-z0-9_]+\.php' | sort -u)

if [ "${#task_names[@]}" -eq 0 ] || [ "${#script_paths[@]}" -eq 0 ]; then
	echo "No SMW task names or maintenance scripts found in the runner case" >&2
	exit 1
fi

for name in "${task_names[@]}"; do
	if ! grep -R -F -q --include='*.php' "$name" "$smw/src" "$smw/maintenance"; then
		echo "SMW $version no longer has task '$name'. Update the runner case." >&2
		exit 1
	fi
done

# The other direction: a name this SMW version can emit must be in the case.
# Otherwise the image build stays green and a wiki skips the new task.
declare -A handled=()
for name in "${task_names[@]}"; do
	handled["$name"]=1
done

resolve_task_const() {
	local file="$1" class="$2" const="$3" value
	if [ "$class" = "self" ]; then
		value=$(sed -n "s/.*const ${const} = '\\([^']*\\)'.*/\\1/p" "$file" | head -1)
	else
		value=$(grep -R -h --include='*.php' -E "const ${const} = '[^']+'" "$smw/src" "$smw/maintenance" \
			| sed -n "s/.*const ${const} = '\\([^']*\\)'.*/\\1/p" | head -1)
	fi
	if [ -z "$value" ]; then
		echo "SMW $version: could not resolve ${class}::${const} passed to addIncompleteTask()." >&2
		exit 1
	fi
	printf '%s\n' "$value"
}

emitted_tasks() {
	local line file content class const
	while IFS= read -r line; do
		file=${line%%:*}
		content=${line#*:}
		content=${content#*:}
		if [[ "$content" == *"function addIncompleteTask"* ]]; then
			continue
		elif [[ "$content" =~ addIncompleteTask\(\ *\'([^\']+)\' ]]; then
			printf '%s\n' "${BASH_REMATCH[1]}"
		elif [[ "$content" =~ addIncompleteTask\(\ *([A-Za-z0-9_]+)::([A-Z0-9_]+) ]]; then
			class=${BASH_REMATCH[1]}
			const=${BASH_REMATCH[2]}
			resolve_task_const "$file" "$class" "$const"
		else
			echo "SMW $version: unrecognized addIncompleteTask() call: $content" >&2
			exit 1
		fi
	done < <(grep -R -n -E --include='*.php' 'addIncompleteTask\(' "$smw/src" "$smw/maintenance")

	# Legacy flags are reported under these names and are not passed to addIncompleteTask().
	grep -E '=> \[ false,' "$smw/src/SetupFile.php" | grep -oE "'smw-[a-z0-9-]+'" | tr -d "'"
}

# Run in this shell. mapfile < <(emitted_tasks) would hide exit 1:
# bash does not fail the parent when a process substitution exits.
emitted_file="$src/emitted-tasks"
emitted_tasks >"$emitted_file"
mapfile -t emitted <"$emitted_file"
if [ "${#emitted[@]}" -eq 0 ]; then
	echo "SMW $version: no incomplete-task names found. Update the assumption check." >&2
	exit 1
fi

for name in "${emitted[@]}"; do
	if [ -z "${handled[$name]:-}" ]; then
		echo "SMW $version reports task '$name', and the runner does not run it." >&2
		exit 1
	fi
done

for path in "${script_paths[@]}"; do
	rel=${path#extensions/SemanticMediaWiki/}
	if [ ! -f "$smw/$rel" ]; then
		echo "SMW $version no longer has $rel. Update the runner case." >&2
		exit 1
	fi
done

# The wrapper clears the legacy flag because the rebuild script does not.
# When the script starts removing it, delete that clear from the wrapper.
if grep -q 'REBUILD_INDEX_RUN_COMPLETE' "$runner_php"; then
	rebuild="$smw/maintenance/rebuildElasticIndex.php"
	store="$smw/src/Elastic/ElasticStore.php"
	client="$smw/src/Elastic/Connection/Client.php"
	if [ ! -f "$rebuild" ]; then
		echo "SMW $version no longer has maintenance/rebuildElasticIndex.php." >&2
		exit 1
	fi
	if grep -q 'REBUILD_INDEX_RUN_COMPLETE' "$rebuild"; then
		echo "SMW $version rebuildElasticIndex.php now mentions REBUILD_INDEX_RUN_COMPLETE." >&2
		echo "Remove the legacy-flag clear from runSmwRebuildElasticIndex.php." >&2
		exit 1
	fi
	if ! grep -q 'REBUILD_INDEX_RUN_INCOMPLETE' "$rebuild"; then
		echo "SMW $version rebuildElasticIndex.php no longer clears REBUILD_INDEX_RUN_INCOMPLETE." >&2
		exit 1
	fi
	# Exit 0 without these lines is not a rebuild. The wrapper refuses to
	# clear the legacy flag unless both checks still match this script.
	if ! grep -q 'Rebuilding indices' "$rebuild" || ! grep -q 'are not available' "$rebuild"; then
		echo "SMW $version rebuildElasticIndex.php no longer prints the rebuild result lines." >&2
		echo "Update runSmwRebuildElasticIndex.php before it clears the legacy flag." >&2
		exit 1
	fi
	if ! grep -q 'Rebuilding indices' "$runner_php" || ! grep -q 'are not available' "$runner_php"; then
		echo "runSmwRebuildElasticIndex.php no longer checks the rebuild result lines." >&2
		exit 1
	fi
	if grep -q -- '--quick' "$runner_php"; then
		echo "rebuildElasticIndex.php does not register --quick. Do not pass it." >&2
		exit 1
	fi
	if ! grep -q "REBUILD_INDEX_RUN_COMPLETE = 'elastic.rebuild_index_run_complete'" "$store"; then
		echo "SMW $version renamed elastic.rebuild_index_run_complete. Update the wrapper." >&2
		exit 1
	fi
	if ! grep -q 'function quick_ping' "$client"; then
		echo "SMW $version Client::quick_ping() is gone. Update the wrapper." >&2
		exit 1
	fi
	if ! grep -q 'private static $ping' "$client"; then
		echo "SMW $version Client::ping() no longer keeps a static cache. Update the wrapper." >&2
		exit 1
	fi
	if ! grep -q 'function isEnabled' "$smw/src/Setup.php" || ! grep -q 'function isValid' "$smw/src/Setup.php"; then
		echo "SMW $version Setup::isEnabled() or isValid() is gone. Update the wrapper." >&2
		exit 1
	fi
	if grep -q 'loadSchema( $GLOBALS )' "$runner_php"; then
		echo "loadSchema() cannot take \$GLOBALS by reference on PHP 8.1+." >&2
		exit 1
	fi
fi

echo "SMW $version maintenance assumptions match the runner"
