# Notes for Claude: dos-plugins

Every Department of Search WordPress plugin is released from this repository (plus the private `openhousesin-plugins` for Open Houses In). The README lists each plugin, its folder and its release tag.

## Where code goes

- **Shared code goes in a shared plugin, never into a site plugin.** Before adding a feature to a site plugin (tier 3), check [`docs/inventory.md`](docs/inventory.md). If another site already has the same thing ("own copy" in the capabilities table), it belongs in a tier 1 or tier 2 plugin instead, as [`docs/plugin-architecture.md`](docs/plugin-architecture.md) defines them.
- **When you add, move or retire a plugin or a shared capability**, update the tables in `docs/inventory.md` in the same pull request.
- **The shared updater** is `shared/class-dos-github-updater.php`. Every plugin carries an identical copy, and `tests/test-shared-copies.php` fails if they drift.

## Releasing

- Bump the plugin header `Version:`, its `*_VERSION` constant and its `CHANGELOG.md`, then release with the tag `<slug>-v<version>` (or the Release plugin workflow, run from `main`).
- **A tag publishes a release, and sites install it automatically** through the updater. Don't tag or run the release workflow without the owner's go-ahead.
- Tests: `for t in tests/test-*.php; do php "$t"; done`. They stub WordPress, so no install is needed.

## This repository is public

- No credentials, API keys, application passwords or `.env` files.
- No personal names, staging hostnames, customer or lead data, or scraped listing pages (test fixtures included).
- Site brand names and public domains are fine.

## Nothing local

Nothing here may depend on a path that exists on only one machine. Use paths relative to the repository, or an environment variable with its default written next to it.
