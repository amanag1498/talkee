// Only explicit Android game builds include the game code. App Store builds
// use false, allowing AOT tree shaking to remove unreachable game code.
const bool gamesInBinary = bool.fromEnvironment(
  'TALKEE_INCLUDE_GAMES',
  defaultValue: false,
);
