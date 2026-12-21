#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."

# Xcode's export pipeline starts a second rsync from PATH. macOS rsync must
# pair with /usr/bin/rsync; Homebrew rsync rejects its legacy options.
export PATH="/usr/bin:/bin:/usr/sbin:/sbin:$PATH"

build_start="$(mktemp)"
trap 'rm -f "$build_start"' EXIT

# Use this entry point for App Store builds. The explicit value documents the
# release intent even though the source default also excludes games.
flutter build ipa --release --dart-define=TALKEE_INCLUDE_GAMES=false "$@"

ipa="$(find build/ios/ipa -maxdepth 1 -name '*.ipa' -type f -newer "$build_start" -print -quit)"
if [[ -z "$ipa" ]]; then
  echo "No IPA was produced" >&2
  exit 1
fi
python3 tool/verify_ios_no_games.py "$ipa"
