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
- `contracts/files/`: the pull's outputs (`manifest.json`, `files.json`, `fingerprints.json`), each a contract too.
- The plugin's own tables (`{prefix}mw_keys`, `{prefix}mw_pulls`, and a release's `{prefix}mw_release_list`,
  `{prefix}mw_releases`, `{prefix}mw_reservations`, always InnoDB) are made by `src/Schema.php`; raise
  `Schema::VERSION` when they change. `stream.php` runs under `SHORTINIT` and loads its classes by path, so
  `src/Stream/Stream.php`, `src/Stream/Push.php` (a release's files pushed in) and what they use (`Schema`, `Changes`,
  `Pull\Out`, `Pull\FileList`, `Pull\FilesIndex`, `Pull\Layout`, `Pull\PrivateDir`, `Pull\Pull`'s constants,
  `Release\Manifest::unit_name`) must work with only `$wpdb` and `get_option`.
- Releases (`src/Release/`): their rows are read, locked and written on a connection of their own (`Release\Db`), never
  through `$wpdb`, so their fingerprints are the pull's and their transaction is theirs alone. Each process works under
  its own lease holder (`Lease::holder()`). A release's manifest comes by the push (unit 0), checked against
  `contracts/files/release-manifest`. A live release is never reversed by request: undoing it is a new release Staging
  builds from `release.get`'s before and after and the kept files (stream list `kept`). The WordPress tests
  commit what a release touches and remove it by hand (`tests/WordPress/ReleaseTest.php`).
- `bin/check-fpm`: a pull under real PHP-FPM (nginx and the official WordPress FPM image on wp-env's network), which
  shows `pull.create` answering before the pull finishes; wp-env's own Apache (mod_php) and the CLI can't. It also
  makes a release (its manifest pushed as unit 0), pushes its file through `stream.php` and the fallback route,
  applies it, and undoes it with a second release, over HTTP.
- `vendor/bin/phpunit`: the unit tests, no WordPress. `bin/check-wordpress`: WordPress's own suite under wp-env
  (needs Docker; `npm install` first).
- Each piece of work is a branch off `main`, merged back fast-forward when tagged, then deleted.
