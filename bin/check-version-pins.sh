#!/usr/bin/env bash
# Fails when WordPress.org serves a newer WooCommerce or Elementor than the one
# the test workflow pins.
#
# usage: check-version-pins.sh [workflow-file]
#
# The pins make a red run ours and not upstream's. Nothing moved them, though:
# WooCommerce stayed on 11.0.1 until 11.4 was out. wp-trunk.yml runs this weekly
# and opens an issue.

set -euo pipefail

workflow=${1:-"$(dirname "$0")/../.github/workflows/testing.yml"}
behind=0

for row in 'WC_VERSION woocommerce' 'ELEMENTOR_VERSION elementor'; do
	read -r key slug <<<"$row"
	pin=$(sed -nE "s/^  ${key}: '([0-9.]+)'[[:space:]]*$/\1/p" "$workflow")
	if [[ ! "$pin" =~ ^[0-9]+(\.[0-9]+)+$ ]]; then
		echo "Could not read ${key} from ${workflow}." >&2
		exit 2
	fi
	latest=$(curl -fsSL --retry 3 "https://api.wordpress.org/plugins/info/1.0/${slug}.json" \
		| grep -oE '"version":"[0-9.]+"' | head -n 1 | sed -E 's/.*:"([0-9.]+)"/\1/' || true)
	if [[ ! "$latest" =~ ^[0-9]+(\.[0-9]+)+$ ]]; then
		echo "WordPress.org gave no version for ${slug}." >&2
		exit 2
	fi
	if [[ "$pin" == "$latest" || "$(printf '%s\n' "$pin" "$latest" | sort -V | tail -n 1)" == "$pin" ]]; then
		echo "${slug}: pinned ${pin}, latest ${latest}"
	else
		echo "${slug}: pinned ${pin}, WordPress.org serves ${latest}. Move ${key} in testing.yml." >&2
		behind=1
	fi
done

exit "$behind"
