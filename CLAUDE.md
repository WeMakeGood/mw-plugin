# mw-plugin

The Managed Word Plugin, installed as `managedword` on every care site and on a site moving onto our hosting. Public,
GPL-2.0-or-later.

**What it does is in the hub,** `MW2611001 Managed Word Platform`: `Design/System.md` → The pieces → Managed Word
Plugin, and the rules every piece follows. Where this repository and `System.md` differ, `System.md` is right. The
previous plugin is `mw-plugin-archive-2026-11` (still installed in the LocalWP site `mw-fixture`): reference only.

## Working here
- PHP 8.1 or later. The JSON Schema library is prefixed (`ManagedWord\Plugin\Vendor\…`) by Strauss on `composer install`.
- `contracts/roles/live/`: the `live` role, owned here. Every operation's request and response is JSON Schema with
  valid and invalid examples beside it; a contract's title is its file name. Operations are a resource and a standard
  method (`pull.create`), a custom verb only where none fits (`release.apply`).
- `vendor/bin/phpunit`: the unit tests, no WordPress. `bin/check-wordpress`: WordPress's own suite under wp-env
  (needs Docker; `npm install` first).
- Each piece of work is a branch off `main`, merged back fast-forward when tagged, then deleted.
