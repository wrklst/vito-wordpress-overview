# WordPress Overview for VitoDeploy

A [VitoDeploy](https://vitodeploy.com) plugin that shows, on one page, which WordPress sites across all your servers
have updates waiting: WordPress core, plugins and themes.

![WordPress Overview inside Vito: sites with waiting updates, one opened with its plugins and the update buttons](docs/screenshot.png)

It is made for people who run many WordPress installations on Vito and want to keep track of what is outdated
without logging in to every site.

## What it does

- Lists every WordPress site of all projects you are a member of in one list, with the server and project of each;
  sites with updates waiting come first.
- Shows for each site the WordPress version and a waiting core update, the PHP version, and how many plugins and
  themes have updates. Open a site to see which plugins and themes, with the installed and the new version.
- Adds an entry **WordPress** to Vito's main navigation, with the number of sites that have updates waiting, and
  opens the overview inside Vito's layout.
- Filters: all sites, sites with updates waiting, sites that are up to date, sites that could not be checked.
- Checks all sites every hour, and on demand with "Check all now" or per site.
- Shows the status inside Vito: the **Features** page of a site shows its WordPress version and waiting updates, the
  **Features** page of a server a summary of its WordPress sites. The action **Status** lists the details.
- Sends a message to the notification channels of the project (Slack, Discord, Telegram, email) when a check finds
  updates that were not waiting before.
- Finds WordPress on its own. Sites of the types WordPress, PHP and PHP Blank are asked on their server whether
  they run WordPress; the others are left out.

A check installs, repairs and deletes nothing. It has WordPress renew its list of waiting updates, and downloads
WP-CLI where it finds none on the server. Updates, repairs and deletions only happen when someone starts them from
the overview.

## Article images

With every check the plugin looks at the images used as article images (featured images) and lists those that lack a
size the theme makes, such as `lg`. Such an image was uploaded before the theme had that size, its processing was cut
off, or a translation plugin copied it before the sizes existed. WordPress itself then shows the whole image; a front
end that reads the sizes from the REST API can fail: one image is enough to take a home page down when an editor puts
it there.

The site then shows **N images incomplete**; its detail lists the first eight, each with an article and missing sizes,
and **Repair images** makes the missing sizes, as the media library would (`wp_update_image_subsizes`), for those who
may change the site. It works through 50 images at a time and goes on with the next ones while a round makes progress,
up to 1,000 images per click.
**Repair images on all sites** above the list does the same on every site with images to repair. The
check and the repair run with the theme loaded, because the theme registers the sizes, and without plugins; when that
fails, they run once more with the plugins (Sage needs Acorn).

What is not counted: images other than JPEG, PNG, WebP and AVIF; the sizes `1536x1536` and `2048x2048`, which
WordPress adds only to offer larger files in `srcset`; a size larger than the image as it is now, also after it was
cut in the media library; and a size WordPress still lists for the image though its file is gone or the theme has
changed its measures since. An image whose file is no longer on the server is only noticed when its metadata lacks
a size as well; it then shows as **N images without file**: no repair brings it back, it has to be uploaded again or
replaced in its article, or deleted with **Delete images without file** (per site, or on all sites at
once). That deletes an image, and what is left of its sizes, when its file is not on the server and the site's own
address for it answers 404 or 410; its articles then show no article image. Not for sites where a plugin keeps the
images elsewhere (S3, a CDN): that plugin is usually not loaded, so images visitors still see can be deleted.

## Installing updates

Open a site in the overview to update a single plugin or theme, all of them, WordPress itself, or everything on that
site. **Update all sites** installs everything that is waiting on every site. The column **Bulk updates** of the
list switches a site between "Included" and "Manual only"; a site that is manual only is left alone by "Update all
sites" and only updated on its own.

- Updates run with WP-CLI as the user of the site, with plugins and themes loaded, as in the WordPress dashboard. A
  site that does not start that way is updated without them.
- Only what the last check found waiting is installed, which usually leaves out commercial plugins (see
  [How a check works](#how-a-check-works)).
- The database is saved first, to `~/.vito-wordpress-overview/backups` of the site user (gzip, readable by that user
  only, newest three kept). If saving fails, nothing is updated. Files are not saved: use Vito's backups for those.
- The front page is requested before and after. A site that answered and now fails is marked "Update failed" and the
  project's notification channels get a message. Nothing is rolled back automatically; restore the database with
  `gunzip -c <file> | wp db import -` and the old version with `wp plugin install <name> --version=<old> --force`.
- Afterwards the object cache is flushed, and the page cache where a purge queue exists in `~/cache-purge`.
- Updates take write access to the project (owner or admin) and are written to the server's logs in Vito.

## Requirements

- VitoDeploy 4.x
- WP-CLI on the server is used when it is installed for every user, such as in `/usr/local/bin`. Where it is not, the
  plugin downloads `wp-cli.phar` into `~/.vito-wordpress-overview` in the home directory of the site user. Nothing is
  installed system-wide.

## Installation

1. In Vito, open **Admin → Plugins** and install the plugin from the repository URL
   `https://github.com/wrklst/vito-wordpress-overview`.
2. Enable the plugin under **Installed**.
3. Open the overview at `/wordpress-overview` on your Vito instance. It is also linked from the **Features** of every
   server and of every site that could run WordPress.
4. The first check starts by itself when the overview is opened; **Check all now** checks all sites again.

## How a check works

For each site the plugin opens one SSH session and runs WP-CLI as the user of the site in the web directory:

```
wp core version
wp core check-update --format=json
wp plugin list   --fields=name,title,status,version,update,update_version,auto_update --format=json
wp theme list    --fields=name,title,status,version,update,update_version,auto_update --format=json
wp option get siteurl
```

These commands run with `--skip-plugins --skip-themes`, so a broken plugin cannot break them, unless it is a must-use
plugin: those are loaded all the same. The look at the [article images](#article-images) that follows loads the theme,
because the theme registers the sizes, and when that fails it runs once more with the plugins. The answers are stored
in the table `wordpress_overview_sites` of your Vito database.

Which updates are waiting is asked anew with every check: WP-CLI (2.12 and later) has WordPress renew its list of them
from wordpress.org. Updates of commercial plugins are usually not found, because such a plugin has to be loaded to
announce them. With WP-CLI 2 they can then be missing in the site's own dashboard as well, until its page for updates
is opened.

## Configuration

Defaults live in [`config.php`](config.php). Override them in Vito's configuration under the key `wordpress-overview`:

| Key | Default | Meaning |
| --- | --- | --- |
| `check_interval_minutes` | `60` | How often all sites are checked |
| `stale_after_hours` | `6` | Checks older than this are marked as old |
| `notify_on_new_updates` | `true` | Whether new waiting updates are sent to the notification channels |
| `vito_navigation` | `true` | Whether Vito's main navigation gets the entry "WordPress" (see below) |
| `backup_before_update` | `true` | Whether the database is saved before updates are installed |
| `backups_to_keep` | `3` | How many of these backups are kept per site |
| `wp_cli_url` | official `wp-cli.phar` | Where WP-CLI is downloaded from when a check finds none |
| `drop_tables_on_uninstall` | `false` | Whether uninstalling also drops the table |

The hourly check is the command `php artisan wordpress-overview:check`; `--site=ID` checks a single site.

## The entry in Vito's navigation

From Vito 4.4 on, the entry is Vito's own: the plugin registers it (after "Sites") and it leads to
`/wordpress-overview`. A small script ([`resources/assets/navigation.js`](resources/assets/navigation.js)), added to
the pages Vito sends, puts the number of sites with updates on it and shows the overview in a frame in place of the
page's content. If the script does not run, the entry still opens the overview on its own page.

Up to Vito 4.3 there is no place for plugins in the navigation, and the script adds the entry itself. That depends on
Vito's markup, which is not a public interface: if it changes, the entry is missing until the plugin follows; Vito
itself is not affected, and the overview stays reachable at `/wordpress-overview`.

Set `vito_navigation` to `false` for no entry and no script.

## Who can see what

The overview shows the sites of all projects the signed-in user is a member of, with any role, because a check
installs, repairs and deletes nothing. Sites of other projects are neither shown nor can they be checked. Installing
updates, and repairing or deleting images, takes the role owner or admin in the project of the site.

## Security

- **Who may do what.** Checking a site takes membership of the project it belongs to. Installing updates, repairing
  or deleting images, and the switch for "Update all sites" take what Vito asks for changing the site. Forms carry
  Vito's CSRF token.
- **As whom it runs.** Every command runs as the user of the site, never as root: Vito logs in as the SSH user of the
  server and, where the site has a user of its own, switches to that user with `sudo -u`.
  Versions are read without loading plugins and themes; `wp-config.php`, must-use plugins and drop-ins such as an
  object cache still run, as they do whenever WordPress starts.
  Checking, repairing and deleting article images loads the theme and, when that fails, runs once more with the
  plugins. Updates load plugins and themes, as the dashboard does.
- **What goes into a command.** Besides the plugin's own settings, the directory, the domain and the PHP version of
  the site as Vito has them, quoted, and names of plugins and themes that the last check found waiting: letters,
  digits, `.`, `_` and `-`, starting with a letter or digit, so a name can never be read as an option by WP-CLI. Of
  article images only the ID goes in, as a whole number.
- **What a site tells is not trusted.** Names, versions and the address a site gives for itself come from the
  site, and whoever runs the site decides what they say. They are shown as text. The address only becomes a link
  when it is an `http` or `https` address; a `javascript:` address would run in Vito with the rights of whoever
  clicks it.
- **WP-CLI.** Where a check finds none, it is downloaded once per site user, over HTTPS, into a directory only that
  user can read, and only kept when it matches the SHA-512 checksum published next to it. The checksum comes from
  the same place as the file: it catches a download that was cut off or damaged, not a publisher that was taken
  over. Install WP-CLI in `/usr/local/bin` yourself if you want to decide which one runs.
- **Backups before updates** are database dumps in `~/.vito-wordpress-overview/backups` of the site user, readable
  by that user only.

## Limitations

- An update is not rolled back automatically when it breaks a site.
- A site whose database is unreachable is not listed under "Could not be checked" but shown as up to date: the
  WordPress version is read from its files, and questions WordPress does not answer count as no updates.
- WordPress multisite networks are listed as one site.

## Development

The plugin only resolves inside a VitoDeploy checkout. `bin/ci` takes care of that: it keeps a checkout in `.vito/`,
installs the plugin into it and runs what the GitHub workflow runs: code style, static analysis, the tests, and a
check with cached routes and configuration, as Vito runs in production.

```sh
bin/ci                  # against Vito 4.4.0
VITO_REF=4.x bin/ci     # against the moving release branch
```

Run it before every push. To have git do that for you:

```sh
printf '#!/usr/bin/env bash\nexec "$(git rev-parse --show-toplevel)/bin/ci"\n' > .git/hooks/pre-push && chmod +x .git/hooks/pre-push
```

<!-- wrklst-plugins:start -->
## Feedback and contributing

Found a bug, something that reads wrong, or a case the plugin does not know? Please
[open an issue](https://github.com/wrklst/vito-wordpress-overview/issues/new). Say which version of the plugin and of Vito you run, and
what you expected. Ideas and pull requests are just as welcome; for anything larger, an issue first saves both sides
work. Before a pull request, run `bin/ci`.

Security issues please not in a public issue: write to [tobias@wrklst.art](mailto:tobias@wrklst.art). The same
address is there for anything else, too.

## More plugins for Vito

Made and used by [WrkLst](https://github.com/wrklst) for their own servers, all open source and installable from
**Admin → Plugins** in Vito:

| Plugin | What it does |
| --- | --- |
| [Dashboard](https://github.com/wrklst/vito-dashboard) | Everything that needs attention on one page: updates, restarts, new versions of Vito and its plugins; with the plugins below also sites and containers that are down, and failed backups. |
| [Site Monitor](https://github.com/wrklst/vito-site-monitor) | Checks every site every few minutes, says when one is down and when it is back, and warns before certificates expire. |
| [Backup Policies](https://github.com/wrklst/vito-backup-policies) | Nightly site backups: files and MySQL or MariaDB databases in one archive, kept as long as you set, with restore. |
| **WordPress Overview** (this one) | All WordPress sites with waiting core, plugin and theme updates, and the updates installed from one place. |
| [Docker Overview](https://github.com/wrklst/vito-docker-overview) | The Docker containers of all servers by compose project: what runs, what can be updated, restart and update with a safe routine. |
| [SSH Access](https://github.com/wrklst/vito-ssh-access) | Who may log in where: keys of people given access to Linux users of servers, and taken away again, one by one. |

### Moving to Vito?

Moving Hetzner Cloud servers from SpinupWP or Laravel Forge? Use the [Vito Migrator](https://github.com/wrklst/migrate-server-to-vito)
together with your AI assistant (we recommend [Herd Studio](https://herd.laravel.com)) to migrate your servers and sites
cleanly: it records what every site is set up with, says what a move would lose, and walks through the move step by step.
<!-- wrklst-plugins:end -->

## License

[GNU Affero General Public License v3.0](LICENSE), the license of VitoDeploy itself.
