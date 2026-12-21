This is `mime` 2.0.0 from https://pub.dev/packages/mime, with one change:
`lib/src/default_extension_map.dart` omits the unused `.atx` mapping to
`application/vnd.antix.game-component`. That mapping's string otherwise appears
in Talkieo's iOS AOT binary through Dio multipart MIME detection. All other
MIME mappings and package APIs are unchanged. The upstream license is in
`LICENSE`.
