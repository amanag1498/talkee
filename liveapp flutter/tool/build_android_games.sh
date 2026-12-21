#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."

# Android keeps the existing game screens and services. Pass any Flutter build
# flags (for example --build-number) to this script.
flutter build appbundle --release --dart-define=TALKEE_INCLUDE_GAMES=true "$@"

aab=build/app/outputs/bundle/release/app-release.aab
asset_entries="$(unzip -Z1 "$aab")"
for game in teen_patti teen_patti/cards fortune_wheel seven_up_down; do
  if ! grep -q "flutter_assets/assets/games/$game/" <<< "$asset_entries"; then
    echo "Android game assets missing: $game" >&2
    exit 1
  fi
done
echo "Android game assets verified: $aab"
