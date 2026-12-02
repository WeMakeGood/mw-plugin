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
- A code folder's own-code hash (`Pull\OwnCode`, `Release\Manifest::hash`) counts its empty folders (`path/` NUL
  newline) beside its files; a code change carries them as `folders` and makes them when it assembles the folder.
- Updates (`src/Update/`): an update is a release of kind `update` (ID `upd_`), made, pushed, checked and read as one
  (`release.create` with its `items` and extra `checks`, `release.get`), its manifest checked against its items
  (`Release\Manifest::update`: a plugin's or theme's folder replaced, WordPress itself as a set). `update.apply`
  (`Run`) applies it in maintenance (`Maintenance`: WordPress's own `.maintenance`, its code the same for every update,
  the pass's hash in `.mw-maintenance`, ending by itself ten minutes after it was last touched; `stream.php` defines
  `MW_PLUGIN_STREAM` so it's let through; the plugin's two REST routes only through core's `index.php`, and only when WordPress parses them as those routes; WordPress's own `wp_installing()` bypasses, `wp-activate.php` and `wp-admin/upgrade.php`, are accepted), checks the site before anything changes (`Checks`), takes a restore point
  (`RestorePoint`: the pull's export, read back by `Statements`), swaps the code, runs the migration in fresh requests
  (`Migrate`, as an administrator through a session of its own), checks again, and rolls back to the restore point if
  anything fails; `Recovery` rolls back one that stopped, but only while its maintenance is still in force (once it
  has lapsed, visitors may have written: the update is held for a person, state `held`, named in `blocked_by`, and
  nothing else is applied until our team resolves it through Staging with `release.update`, accepted or
  rolled back by hand); the database is restored at most once per update (step
  `restored`). Recovery runs in whatever request finds it, with PHP's time limit lifted
  and the client's leaving ignored (PHP-FPM's `request_terminate_timeout` can't be lifted from PHP: a rollback cut
  off by it is taken up again by Recovery once its lease runs out). The update's own requests go to the site's own address through the Requests library itself, never WordPress's
  HTTP API (no plugin's hook sees their pass or cookie); the filter `mw_update_loopback` sends them elsewhere (tests, a
  host that can't reach itself) and sees only their address.
- The history (`src/History/`): every change on the site, who made it and which code, 90 days, in `{prefix}mw_journal`
  (the plugin's own: never released, restored or pulled with rows). `Hooks` hears WordPress (posts, meta, options,
  terms, users, comments, links, code) and plugins' own tables through `$wpdb`'s `query` filter (as whole tables);
  `Journal` works out who (`actor()`: Managed Word's request, release or update first, with the request's `by`; then
  queue, cron, cli, the signed-in user, rest, visitor) and which code (`source()`: a bounded backtrace), gathers a
  request's writes (at most `Journal::CAP` entries; more are counted, and the count recorded) and writes them when the
  request ends, through WordPress's own mysqli handle used raw only when it's provably safe (`Journal::site()`: `$wpdb`
  exactly `wpdb`; a SELECT answers; autocommit on and no transaction open, however opened, as `SET TRANSACTION READ
  WRITE` finds (refused with 1568 while one is; no privilege needed); utf8mb4), its lock waits set to 5 s and put back after, never closed, unseen by its `query` filter and SAVEQUERIES, else on the history's own connection (`Journal::db()`:
  one attempt, a 2-second connect timeout, one `SET SESSION`), never printing an error. Reads, releases and drift use
  the history's own connection. Automatic
  actors' entries (visitor, cron, queue, rest, cli) are upserted into a fixed ten-minute window (`upsert_key`), one
  statement for a batch, their parts the first writer's; a person's, the agent's and Managed Word's are joined exactly
  to an entry begun within ten minutes (`Entry`), found by one lookup, each join an atomic merge (written only while
  the entry's count is as read; read again and merged again otherwise). History is read on its own connection too. A name's identity is the string WordPress holds: the history's
  own connections use WordPress's character set (`Journal::wp_charset()`), values a release or drift.get read on
  utf8mb4 are turned back into it (`Journal::as_wordpress()`: Windows-1252 bytes on a latin1 install), and every write,
  lookup, filter and `latest()` passes names through `Journal::storable()`. Values are never recorded. Releases and
  updates write through their own connection, unseen by the hooks: each records its applied changes itself
  (`History::record_release`, with `by_person` from its record, at its applied time, on the history's connection,
  READ COMMITTED, each statement committed as it goes (no long transaction, nothing held that would keep a visitor's
  write waiting), then `history_recorded` on its record; the daily cron's `History::recover` records again whole
  any applied release whose recording stopped, three
  tries in all, then gives it up and says so: an entry `history`, part `not_recorded`, and the history's problem); an update rolled back has its entries removed.
  A write to WordPress's own tables made around its functions (a plugin's own SQL through `$wpdb`, WP-CLI's
  search-replace: `Hooks::direct()`, from the file that called `$wpdb`) is recorded as what its WHERE clause
  (or a one-row INSERT) plainly names (`Queries::named`: an option, an object's meta key) or else the whole table
  (`table:postmeta`), and not at all when it touches only transients; the db.php drop-in's frames count as the
  database layer; drift.get gives it, `direct: true`, for any row of that table when it's later (by `at`) than the row's own
  latest entry (found in SQL: `cols`, and the parts column matched with LIKE).
  Left out as WordPress's own scratch or bookkeeping: transients, `cron`, `rewrite_rules`, `session_tokens`, revisions,
  auto-drafts and the post meta in `Hooks::BOOKKEEPING`. A status changed outside `wp_insert_post` (`wp_publish_post`,
  a scheduled post publishing) is caught by `transition_post_status`. Counts WordPress derives and writes straight to
  its own tables (a post's `comment_count`, a term's `count`) aren't recorded: they follow from changes that are.
  While the stored schema version is behind the code's (`Schema::current()`, an upgrade not yet done or under way in
  another request, which holds `GET_LOCK`), the history writes nothing, drift.get gives no history, `recover()` waits,
  and release.apply and update.apply answer busy.
  A known limit: a release's entries are stamped at the end of the second it finished (`.999999`) and drift.get ranks
  by `at`, so a live write made after the release's rows committed but within that same second ranks below the
  release, and drift.get reports the release as the row's latest.
  Another: drift.get reads a row's history on the history's own connection, outside the snapshot the row was read in,
  so a write committed between the two can appear in the history but not in the row (it errs toward a newer actor).
  A name that isn't valid UTF-8 (possible only on a latin1 site) is stored and found, but can't be used as a
  `history.list` filter, since JSON carries it as `?`.
  `history.list` (care), drift.get's `history`, retention (`History::prune`, daily) and Tools → Site history
  (`Screen`, with its CSV export). `tests/Measure/history.php` measures its cost, with and without the plugin;
  `tests/Measure/history-release.php` records a large release under a 128M limit (the suite runs it at 63,360 changes).
- Pausing (`src/Pause/`): `site.pause` and `site.resume`, hosting only, for a move's final copy. The pause is the option
  `mw_pause` (never pulled or released); visitors get the update's own maintenance gate (`Maintenance::pause()`: no
  pass, the file's time set ten minutes before the pause ends, so WordPress honours it exactly until then with nothing
  renewing it). While paused no cron event is ready (`pre_get_ready_cron_jobs`), WP-CLI's `cron event run` and
  `action-scheduler run` are refused, Action Scheduler runs no batch (mail isn't held: it writes nothing to the copy),
  and release.apply, update.apply and reservation.create
  answer busy with `paused` after taking the lease (the pause writes its option, then reads the lease; they take the
  lease, then read the option). A pause that runs out ends itself on the next request that loads the plugin.
  `site.pause`'s answer and `site.get` while paused give `running` (WordPress's cron lock, Action Scheduler's actions in
  progress) and `settle` (the longest a web request can still run: max of `max_execution_time`, Action Scheduler's
  time limit and `WP_CRON_LOCK_TIMEOUT`; null when PHP sets no limit). Runs started from the command line (a system
  cron's `wp cron event run`, WP-CLI) are invisible to both, so hosting waits at least `settle`, and at least 300 s,
  after the pause before the final copy.
  `site.pause {moved: true}`, once the move has succeeded, makes it permanent: the file's time 2038-01-19 (the latest
  every filesystem holds), so WordPress keeps honouring it; only `site.resume` ends it, while the keys still exist. A move
  pull also writes `config.json` (`Pull\Config`: wp-config.php tokenised, never run).
- `tests/WordPress/UpdateTest.php` drives real updates whose own requests wp-env's web server (Apache) answers, so the
  test process waits out that server's compiled-code revalidation after each swap, and each test's plugin has a folder
  name of its own. Its core test fetches WordPress's packages from wordpress.org into the container's `/tmp/mw-core`
  (skipped offline). `tests/Measure/restore-point.php` times a restore point on a database of a given size.
- `bin/check-fpm`: a pull under real PHP-FPM (nginx and the official WordPress FPM image on wp-env's network), which
  shows `pull.create` answering before the pull finishes; wp-env's own Apache (mod_php) and the CLI can't. It also
  makes a release (its manifest pushed as unit 0), pushes its file through `stream.php` and the fallback route,
  applies it, and undoes it with a second release, over HTTP; and applies an update to a test plugin.
- `vendor/bin/phpunit`: the unit tests, no WordPress. `bin/check-wordpress`: WordPress's own suite under wp-env
  (needs Docker; `npm install` first).
- Each piece of work is a branch off `main`, merged back fast-forward when tagged, then deleted.
