# zFolio Connector

A WordPress plugin by [Bristlecone IT Services](https://bristleconeit.com) that shows zFolio documents and folders on a WordPress site, styled by its theme. Content is stored in WordPress and refreshed when it changes in zFolio.

- WordPress.org: [zFolio Connector](https://wordpress.org/plugins/bristlecone-zfolio/)
- Plugin slug and text domain: `bristlecone-zfolio`
- What it does, for site owners: [readme.txt](readme.txt)
- The feed it reads: [docs/zfolio-feed/v1](docs/zfolio-feed/v1/README.md)

## Requirements

- WordPress 6.4 or later
- PHP 8.3 or later

## Development

This directory is the plugin root. Changes land on `main` by pull request only, and every pull request is squash-merged. Dependabot keeps GitHub Actions and Composer dependencies current.

```sh
composer install
composer test        # unit tests, then integration tests
composer lint        # WordPress coding standards
```

`composer test:unit` runs the tests that need no database. `composer test:integration` installs a fresh WordPress into a MySQL or MariaDB database and runs the plugin against it, so it needs a database it may empty. Point it at one with these environment variables:

| Variable | Default |
| --- | --- |
| `WP_TESTS_DB_HOST` | `localhost` |
| `WP_TESTS_DB_NAME` | `wordpress_test` |
| `WP_TESTS_DB_USER` | `root` |
| `WP_TESTS_DB_PASSWORD` | (empty) |

The tests use tables prefixed `zftests_` and drop them before each run. CI runs both suites on PHP 8.3, 8.4, and 8.5, against WordPress 6.4 (the oldest supported release) and the latest release.

Files used only for development (`.github/`, tests, tooling) are kept out of the release zip by `.distignore` and `.gitattributes`. `bin/build-zip.sh` builds the zip and checks that the plugin header, `BRISTLECONE_ZFOLIO_VERSION`, the readme's `Stable tag`, its changelog, and its upgrade notice agree.

## Shared Bristlecone Menu

The Bristlecone plugins share one top-level admin menu, **Bristlecone** (slug `bristlecone`, capability `manage_options`, the bold B icon). Whichever plugin loads first creates it, the others add their own pages under it, and the plugin that created it removes the duplicate first submenu item. The guard is the same in every plugin, and `tests/Integration/MenuRegistrationTest.php` checks it. Each plugin hooks `admin_menu` at its own priority:

| Plugin | `admin_menu` priority |
| --- | --- |
| Bristlecone Admin Styles | 9 |
| Bristlecone Markdown | 10 |
| zFolio Connector | 11 |

A new Bristlecone plugin takes the next free priority and adds itself to this table in every plugin.

## Web Pages

Every public page about zFolio Connector, site by site. After each release or any change a visitor can see, check every page on this list and bring it current in the same session, with the release's notes taken from the `readme.txt` changelog. Add a new page here when it is published.

| Site | Page | What It Carries |
| --- | --- | --- |
| bristleconeit.com | [https://bristleconeit.com/bristlecone-zfolio/](https://bristleconeit.com/bristlecone-zfolio/) | Product page: features, requirements, links, and release notes |
| bristleconeit.com | [https://bristleconeit.com/wordpress-plugins/](https://bristleconeit.com/wordpress-plugins/) | Plugins index: one card with summary, current version, and links |
| bristleconeit.com | [https://bristleconeit.com/freeware/](https://bristleconeit.com/freeware/) | Freeware list: one-line summary and link |
| WordPress.org | [https://wordpress.org/plugins/bristlecone-zfolio/](https://wordpress.org/plugins/bristlecone-zfolio/) | Directory listing, built from `readme.txt` by each release |

## Security

Please report a vulnerability privately through [GitHub's private vulnerability reporting](https://github.com/BITS-Freeware/bits-wp-zfolio/security/advisories/new), not in a public issue. See [SECURITY.md](SECURITY.md).

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
