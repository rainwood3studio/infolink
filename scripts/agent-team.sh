#!/bin/bash
# Weekly AI executive briefs for the INFOLINK ops hub (docs/03-integration.md §5).
#
# Usage: scripts/agent-team.sh [--dry-run]
#
# Runs the four executives' `agent-brief` jobs one after another through scripts/claude-analysis.sh
# (cfo → coo → cto → cso). A failure does not stop the next executive; the exit code is 1 if any of them failed.
# --dry-run is passed through (prompt only, nothing is sent to claude). Opt-in: installed only by
# scripts/install-launchd.sh --with-agent-team (tw.infolink.agent-team, Sunday 21:00).

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
RUNNER="${SCRIPT_DIR}/claude-analysis.sh"

PASS_ARGS=()
for arg in "$@"; do
    case "$arg" in
        --dry-run) PASS_ARGS+=(--dry-run) ;;
        -h|--help) sed -n '2,10p' "$0"; exit 0 ;;
        *) echo "unknown argument: $arg" >&2; echo "usage: $0 [--dry-run]" >&2; exit 2 ;;
    esac
done

failed=0
for agent in cfo coo cto cso; do
    echo "== agent-brief ${agent} ==" >&2
    if ! /bin/bash "$RUNNER" ${PASS_ARGS[@]+"${PASS_ARGS[@]}"} agent-brief "$agent"; then
        echo "agent-brief ${agent} failed" >&2
        failed=$((failed + 1))
    fi
done

(( failed == 0 )) || { echo "${failed} agent brief(s) failed" >&2; exit 1; }
exit 0
