#!/usr/bin/env python3
"""Fail if an App Store IPA still contains Talkieo game assets or code markers."""

import pathlib
import sys
import zipfile


MARKERS = (
    b"assets/games/",
    b"application/vnd.antix.game-component",
    b"casino_rounded",
    b"assets/images/animations/coin.json",
    b"teen_patti",
    b"TeenPatti",
    b"fortune_wheel",
    b"FortuneWheel",
    b"seven_up_down",
    b"SevenUpDown",
    b"GreedyGame",
    b"game_bet_debit",
    b"game_payout_credit",
)


def main() -> int:
    if len(sys.argv) != 2:
        print("Usage: verify_ios_no_games.py path/to/app.ipa|Runner.app", file=sys.stderr)
        return 2

    artifact = pathlib.Path(sys.argv[1])
    if not artifact.exists():
        print(f"iOS artifact not found: {artifact}", file=sys.stderr)
        return 2

    findings = []
    if artifact.is_dir() and artifact.suffix == ".app":
        entries = [p for p in artifact.rglob("*") if p.is_file()]
        executable_entries = [p for p in entries if p.as_posix().endswith("/App.framework/App")]
        if not executable_entries:
            print("Flutter AOT executable not found in app", file=sys.stderr)
            return 2
        for path in entries:
            name = path.as_posix()
            if "/flutter_assets/assets/games/" in name:
                findings.append(f"game asset: {name}")
            content = path.read_bytes()
            for marker in MARKERS:
                if marker in content:
                    findings.append(f"bundle content: {marker.decode()} in {name}")
    elif artifact.is_file() and artifact.suffix == ".ipa":
        with zipfile.ZipFile(artifact) as archive:
            entries = archive.namelist()
            executable_entries = [
                name for name in entries
                if name.startswith("Payload/") and name.endswith("/App.framework/App")
            ]
            if not executable_entries:
                print("Flutter AOT executable not found in IPA", file=sys.stderr)
                return 2
            for name in entries:
                if "/flutter_assets/assets/games/" in name:
                    findings.append(f"game asset: {name}")
                if name.endswith("/"):
                    continue
                content = archive.read(name)
                for marker in MARKERS:
                    if marker in content:
                        findings.append(f"bundle content: {marker.decode()} in {name}")
    else:
        print(f"Expected an IPA or .app directory: {artifact}", file=sys.stderr)
        return 2

    if findings:
        print("iOS game exclusion FAILED:", *findings, sep="\n- ", file=sys.stderr)
        return 1
    print(f"iOS game exclusion passed: {artifact}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
