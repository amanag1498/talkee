# Platform game builds

Use the scripts in this directory for store builds:

- `bash tool/build_ios_no_games.sh` builds a signed iOS IPA with `TALKEE_INCLUDE_GAMES=false` and scans the IPA for game code and assets. Configure Xcode signing first. For an unsigned local check, run `flutter build ios --release --no-codesign --dart-define=TALKEE_INCLUDE_GAMES=false` and then `python3 tool/verify_ios_no_games.py build/ios/iphoneos/Runner.app`.
- `bash tool/build_android_games.sh` builds an Android AAB with `TALKEE_INCLUDE_GAMES=true` and checks the packaged game assets.

The default switch is false. Always use the Android script for Android releases. Game assets are restricted to Android in `pubspec.yaml`. A local `mime` override removes an unrelated `.atx` game MIME entry that would otherwise remain in the iOS binary; keep this override when updating dependencies until upstream no longer includes that entry.

The Laravel backend must be deployed for iOS game flags and game API denial to take effect. The app's compile-time exclusion works independently of that deployment. To consider games on iOS later, review store policy and legal requirements, then update the Flutter switch, iOS asset list, backend iOS policy, and release verifier together. A remote feature flag alone cannot add code or assets to an existing iOS binary.
