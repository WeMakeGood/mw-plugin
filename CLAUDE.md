# mw-plugin

The Managed Word Plugin, installed as `managedword` on every care site and on a site moving onto our hosting. Public,
GPL-2.0-or-later.

**What it does is in the hub,** `MW2611001 Managed Word Platform`: `Design/System.md` → The pieces → Managed Word
Plugin, and the rules every piece follows. Where this repository and `System.md` differ, `System.md` is right. The
previous plugin is `mw-plugin-archive-2026-11` (still installed in the LocalWP site `mw-fixture`): reference only.

## Human review: nothing a person uses is done until a person has tried it

Rule of the platform hub (Chris, 2026-12-08), binding here: any change whose behaviour a person meets (a customer, an owner, a developer or our team: a page, a checkout, an account screen, an email, a site or server set up, an app, a move, a release, an update, a report) isn't done, merged as finished or released until a person has tried it and answered. Purely synthetic coverage (a function consistently returns the right result) is exempt. The session that did the work prepares a human review in the hub's `Reviews/<what> human review <date>/`, from `Reviews/TEMPLATE human review.md`: the thing ready to try (never live or real money unless Chris chose that), a script of steps with what the reviewer should see, the questions it answers (each tied to `Design/Product.md`), and a place for the reviewer's response, which the session acts on. Until it's accepted, the work is "waiting on review"; a passing test is reported as what it is, never as "it works". The rule in full: `/Users/chris.frazier.wemakegood.org/Library/CloudStorage/GoogleDrive-chris.frazier@wemakegood.org/Shared drives/MG - Operations/Projects/2) Active/MW2611001 Managed Word Platform/CLAUDE.md` → Rules for all work on the platform.

**Interfaces (Chris, 2026-12-08), binding here too:** anything a person sees or uses (an admin screen, a page, a form or panel, a checkout field, an email, a page a site shows) is agreed with Chris in a Look Lab (the `running-look-labs` skill) before any of it is built, and each build step that changes what someone sees ends with links to it running in a test environment so he can check it as it comes along. An interface built without a lab isn't agreed and goes through one before release.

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
- Moves: `site.link` for `hosting` on a site already linked as the same site, at its linked address, adds the move's keys
  and keeps the others and the link (a care site moving keeps care's keys); any other link starts afresh. Hosting's key
  may remove itself with `key.delete`, and removes only hosting's keys and adds only hosting's keys, never under another caller's key's ID (`Keys::hosting_only`, in `key.create` and a move's keep-link); a key a `site.link` brings needn't be allowed
  `site.link` itself (a move's never is) (a move's key is the only key hosting holds, and revoking it ends the move), and
  `key.delete` is answered even after the site's address changed, since it only takes access away.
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
- Restores (`src/Restore/`): `restore.create`, `restore.get`, `restore.apply`, `restore.update` (a stopped restore
  ended, `abandoned`, with a note and the step it stopped at; before the swap its working tables dropped, after it the
  swap finished by `repair()` and the plugin kept active, then maintenance off, no longer named), Backups and hosting (a
  move's copy loaded into the new install on its own server) only (no other caller's key can ever be allowed them), answered by `restore.php` beside `stream.php` and by the signed route where WordPress runs
  whole. `restore.php` refuses a request without well-formed headers before WordPress is touched, then loads WordPress
  only under `SHORTINIT` (with `MW_PLUGIN_STREAM`); when even that fails (an error thrown, a fatal error, or WordPress
  ending the request while it loads, caught by a shutdown function with its output dropped), it answers with nothing of
  WordPress (`Env::bare`): the database's settings, `$table_prefix`, `WP_CONTENT_DIR` and `UPLOADS` read from
  wp-config.php by `Pull\Config::settings` (literals only). Nothing about why is said before a signature (or
  a push's token) is checked: without literal database settings, or a database that answers, the reply is a bare
  `unavailable` (passes, `why` empty); a folder setting that isn't literal is refused `config_not_literal` only to a
  verified request (our team restores by hand). `X-MW-WordPress` (`database`, `none`) is sent only once verified. Signed requests pass the signed route's own
  checks (`Request\Envelope`), with keys, link and one-use values read on the plugin's own connection. Everything a
  restore reads or writes goes through `Env` on `Release\Db`, never `$wpdb` or WordPress's caches; the lease through
  `DbLeaseStore` (the same row and JSON as `WordPressLeaseStore`). A restore is its caller's (Backups', or hosting's): any key of that caller reads, applies, resumes or resolves it, and no other caller's (`owner_key` is `<caller>:<key>`; one without a caller is Backups': hosting's restore operations never reached a released plugin before callers were recorded, so no hosting restore without one can exist). Hosting restores only into a move's new install: linked for hosting and holding no other caller's key (`Restores::hosting_may`), a record of kind `restore` (ID `rst_`)
  in the release tables, its folder `release-<id>` (cleaned up as a release's: `Releases::DIR_RE`). Its units: 0 the
  manifest (`files/restore-manifest`: prefix, layout, lists' sizes, `leave_alone`), 1 the dump (the pull's
  `database.sql.gz` format), 2 to 4 each walked root's list (`files/restore-list`, a line per entry, in a depth-first
  walk's byte order: the path with `/` as NUL), then n 5 to 7 and f its line for each file of more than 0 bytes. Pushes
  go to `restore.php` (`Restore\Endpoint::push`, reusing `Push::receive`), or the stream's fallback route while
  WordPress runs; never `stream.php`. `Lists` checks the manifest (the site's prefix; its roots laid out now as the
  backup's: `Layout::plan` compared with the pull's `roots`) and then the lists a line at a time, writing the file
  units in one transaction. The roots are `Layout::current()` under WordPress whole, else the newest pull's recorded
  roots (each still that folder), else as WordPress works them out with no plugin; recorded at the check, and the apply
  refused if they've moved. `Run` (the apply): refused busy (paused, a release/update or another restore stopped, a
  lease held, another tool's or an update's maintenance, tables behind); `ready()` reads again every unit it needs and,
  for each file not pushed, the site's own (the same size and SHA-256 needs no push), refuses a link where the
  backup has a folder, and runs the update's `RestorePoint::preflight` (no trigger, trial creates) and `fits` (the dump's
  longest statement within `max_allowed_packet`), all before maintenance; then maintenance (the update's gate, written without WordPress through `Maintenance::place`),
  `Restores::ACTIVE` (an own option), the dump loaded beside the site's tables and swapped in by one RENAME
  (`RestorePoint::backup`: the plugin's own tables in it passed over, live's own options copied in (each keeping its `option_id` where the backup leaves it free, and given a new one where a row of the backup holds it: a move's copy from another install), and live's `home` and `siteurl` written into the backup's own rows, their `option_id`s kept: a restore never changes the site's address, so the link still matches; a restore of a copy stops before its swap when the disk it loads on falls under 1 GiB free, `RestorePoint::DISK_RESERVE`, filter `mw_restore_disk_reserve`, and an update's roll-back never stops for it); a failure up to
  the swap changes nothing and leaves the restore created with code and why. The lease is renewed (forced) immediately before the marker and the RENAME, and the loader ticks every 20 statements
  and every 2 s of wall time. Just before the RENAME, `mw_restore_swapped` (the restore's ID and what the swap leaves to repair) is written into
  the loaded options table, so the swap and its record are one act: a crash between them is read from live's options on
  resume and by Recovery, and the dump is never loaded twice; it's removed when the restore ends. From the swap: `step` recorded, maintenance
  held on (`Maintenance::forever`: the moved pause's time, untouched by `refresh`, left by `sweep` while ACTIVE names
  it); each root made exactly its list (`Tree`: merged with the live walk, a folder's names at a time; put by
  `.mw-restore-*.tmp` and rename; never touched: the plugin's folder, the private folder, nested roots, `wp-config.php`
  at WordPress's top always and wherever WordPress finds it, a `.env` beside either, and what it includes by a literal
  path (`Config::includes`), the maintenance files, a folder holding another WordPress (its
  `wp-settings.php` and `wp-includes/version.php`) or that is a mount point (`FileList::apart`; never WordPress's own
  folders, `FileList::own_folders`), which the pull leaves out too and names in its manifest's `not_walked`, and what
  the backup's own `not_walked` names (carried in the restore manifest), each reported in `passed_over`, `leave_alone`, links unless a file replaces one at its very path; the backup's own copy of the plugin under
  any folder name, found by its `managedword.php` header); a listed `.user.ini` is not put in place by `Tree` (one on the site is left as it is): it names paths on the backup's server, and PHP-FPM fails every request, the restore's own included, when one names a file that isn't there. Once every root is made, before the checks, `HostFiles` goes through the lists again and puts each in place adapted (`HostSettings`: a prepend or append file found by the longest tail of its path under WordPress's, the content or the uploads folder gets this server's path; any other setting naming a path that isn't here is commented out with a line saying so; nothing changes otherwise, and a file needing no change is the backup's exactly). Its source is the pushed unit, else the site's file when it is still the backup's, else the backup's own bytes kept in the private folder (`restore-host/`) whenever a file was changed, which `ready()` counts as the site holding it: a later restore of the same backup (a move's final copy), whose unchanged file the pusher doesn't send again, needs no push. What it changed is kept in the record's `checks` (`host_settings`: root, path, setting, `moved` or `left_out`, at most 100), not in any answer: a reader's own copy of the contract refuses a field it doesn't know. The step stays the last root's (an older reader's `step` enum has no other); a restore taken up again repeats the pass; after the swap the plugin is kept active under live's folder
  name (`keep_active`);
  OPcache reset; checks (`Restore\Checks`: home and wp-login.php through maintenance's pass, to the server that answered
  the request, or `Update\Loopback` from the CLI; they gate nothing: outcome `restored` or `checks_failed`); the change
  mark raised; history (`site`, action `restore`, parts `database`, `files`). A process that died before the swap (its lease run out, its recorded `connection_id` gone
  from `information_schema.PROCESSLIST`, or, where that can't be read, its lease lapsed more than twice its length ago;
  step before `swapped`, and no swap marker when read again under the lease) is ended by the next boot
  (`Restore\Recovery`: failed `stopped`, nothing changed, working tables dropped, maintenance and
  the autoloaded marker cleared). A stop after the swap leaves it
  `applying`, in maintenance, named `blocked_by` (site.get; release.apply, update.apply, reservation.create, pull.create
  and site.pause refuse busy through `Restores::refuse`; no cron event is ready and Action Scheduler and WP-CLI's
  `cron event run`/`action-scheduler run` don't run, as while paused: `Pause::held_why`); restore.apply again resumes from its step (the dump never
  loaded twice: `RestorePoint::repair`), and within a root from its recorded cursor (`progress`, written every 500 entries
  or 10 s: the key of the last entry made; everything up to it is passed over unread); a failure on the same entry as
  the last is counted in why. On a root whose filesystem ignores case (`Files::case_blind`), a list with two names in one
  folder differing only by case is refused, and the protected names are matched whatever their case. Known limits: the REST prefix in the gate written without WordPress is `wp-json` (a filtered one
  isn't known). `tests/Measure/restore.php` measures a root of 100,000 files under 128M (about 2 MiB above WordPress's
  own). `tests/Support/Restorer.php` plays Backups for the tests and the FPM check.
- `tests/WordPress/UpdateTest.php` drives real updates whose own requests wp-env's web server (Apache) answers, so the
  test process waits out that server's compiled-code revalidation after each swap, and each test's plugin has a folder
  name of its own. Its core test fetches WordPress's packages from wordpress.org into the container's `/tmp/mw-core`
  (skipped offline). `tests/Measure/restore-point.php` times a restore point on a database of a given size.
- `bin/check-fpm`: a pull under real PHP-FPM (nginx and the official WordPress FPM image on wp-env's network), which
  shows `pull.create` answering before the pull finishes; wp-env's own Apache (mod_php) and the CLI can't. It also
  makes a release (its manifest pushed as unit 0), pushes its file through `stream.php` and the fallback route,
  applies it, and undoes it with a second release, over HTTP; applies an update to a test plugin; and restores a backup
  of the site through `restore.php` (its pushes in bodies of 1 MB, nginx's default limit).
- `bin/build-zip`: the plugin as installed, `dist/managedword.zip` (from git's HEAD; schemas without their examples,
  the prefixed library, Composer's autoloader without development packages; reproducible), with its SHA-256 beside it.
  Hosting installs it on a move's new install, and on our own old copy of a site moving between our servers.
- `vendor/bin/phpunit`: the unit tests, no WordPress. `bin/check-wordpress`: WordPress's own suite under wp-env
  (needs Docker; `npm install` first).
- Each piece of work is a branch off `main`, merged back fast-forward when tagged, then deleted.
