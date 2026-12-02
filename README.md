# Managed Word

The Managed Word Plugin links a WordPress site to [Managed Word](https://managedword.com) care. Once linked, it
answers Managed Word's signed requests: copies of the site for its staging site and its backups, releases and
updates that were checked on the staging site first, the site's 90-day history of changes, and recovery when the site
won't start.

It only answers: it never calls out, and it holds only public keys, so a copy of the site's database can't give it
orders.

## Requirements

PHP 8.1 or later and WordPress 6.5 or later. On an older host the plugin stands down with a notice in the
site's admin instead of running.

## Linking a site

1. Install and activate the plugin.
2. Go to **Settings → Managed Word** and choose **Make a code**.
3. Enter the code in your Managed Word account within an hour.

## The site's history

The plugin keeps a 90-day history of every change on the site: what changed (never its values), when, who made it
(the site's own user, by login, or the person at Managed Word behind a release) and which plugin's or theme's code made
it. Administrators see it under **Tools → Site history**, and can export it as CSV.

## Licence

GPL-2.0-or-later. See `LICENSE`.
