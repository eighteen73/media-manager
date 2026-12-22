# Media Manager

Native media folders, private media, shared multisite media, and safety-first cleanup for WordPress.

## Requirements

- WordPress 6.8+
- PHP 7.4+
- Node 20+ for development builds
- Docker (required by `@wordpress/env`) for development testing

## Development

```bash
composer install
npm install
npm run build
npm run env:start
npm run test:unit
npm run test:php
npm run test:e2e
```

| Script | Purpose |
|--------|---------|
| `npm run env:start` | Start Docker wp-env (dev `:8888`, tests `:8889`) |
| `npm run env:stop` | Stop wp-env |
| `npm run env:destroy` | Destroy containers and volumes (needed after env config changes) |
| `npm run test:unit` | Jest unit/component tests (no WordPress required) |
| `npm run test:php` | PHPUnit integration tests inside wp-env `tests-cli` |
| `npm run test:e2e` | Playwright E2E against the tests site (`:8889`) |
| `npm run test:e2e:ui` | Playwright UI mode |
| `npm run test` | Run unit, PHP, then E2E |
| `npm run lint` | CSS/JS/PHP lint |
| `composer test` | PHPUnit only (expects WordPress test lib; prefer `npm run test:php` on the host) |

Default wp-env credentials: `admin` / `password`.

`npm run build` must succeed before E2E. First-time Playwright setup:

```bash
npm run playwright:install
```

E2E global setup authenticates as admin and activates Media Manager on the tests site (`:8889`).

## Finding unused media

**Tools → Unused Media** lists media that isn't used anywhere. From there you can move files to a bin, restore them, or delete them permanently. See [The bin](#the-bin).

1. Press **Scan media**. The scan runs while the page is open. If you leave, it pauses and carries on when you come back.
2. Look through the images, documents, and audio and video. Filter by status or folder, search, sort, or export the list as a CSV.
3. Press **Keep** on anything that should stay, so it isn't listed again. This applies to everyone. To undo it, filter by **Protected** and choose **Stop keeping**.

To leave out a whole folder and the folders inside it, edit the folder in the Media Library and tick **Never list these files as unused**.

The screen needs the `media_manager_manage_cleanup` capability, which only administrators have by default. Files in folders someone can't open are left out of their list, totals and export.

### WP-CLI

The same scan and results are available from the command line:

```bash
wp media-manager scan                                  # Check the whole site (seconds on most sites)
wp media-manager unused                                # Unused images from the last scan
wp media-manager unused --type=document --format=csv   # Documents, or `media` for audio and video, or `all`
wp media-manager unused --status=possible --type=all   # Files that may be in use
wp media-manager usage 123                             # Where a file is used, checked live
```

The `wp media-manager bin` commands are described under [The bin](#the-bin).

Every file has one status:

| Status | Meaning |
|--------|---------|
| `used` | In content, custom fields (ACF included), terms, user profiles, settings or the active theme's files. Drafts, private posts and posts in the Trash count. |
| `protected` | No use found, but it's marked to keep, private, or in a private folder or one that's never listed. |
| `possible` | Mentioned somewhere that may not be a real use, such as another plugin's table. Check these by hand. |
| `unused` | No use found. The list notes files that appear in old revisions, and the post each file was uploaded to. |
| `unchecked` | Uploaded since the last scan. |

The scan is built for block-based sites. It hasn't been tested with page builders such as Elementor or Divi, so don't rely on its results there.

On multilingual sites, WPML and Polylang add a library entry for each language, usually all sharing one file. Entries that share a file always have the same status, so if one language uses it, none of them are listed as unused. A translation with its own file is `possible` while another language's version is in use, because these plugins can swap one for the other when a page loads.

A scan can't see links from emails, search engines or other websites, so check documents before removing any. The network's shared library site can't be scanned yet, because its files are used on other sites.

### The bin

**Move to bin** takes files off the site without deleting them. The original and every resized copy move out of uploads into private storage, and the file leaves the Media Library. Anything that still links to it breaks, so mistakes show up while they can still be undone. A CDN or browser may show its own copy for a while longer.

- **Checked again first.** The whole site is read again just before anything moves. Only files that are still `unused` are moved. The rest are left alone, with the reason.
- **Every matching file** can be changed at once: select the whole page, choose **Select all 250 matching files** above the list, then use **Move to bin** or **Keep** as usual. It follows the search and filters, counts the files before you confirm, and works in steps with a progress bar. If you stop or close the page, the rest stay as they are. The bin works the same way. In the unused lists, filter by a status first.
- **Restore** puts every file back where it was, with the same ID, folders and details. It never overwrites another file, and new uploads can't take a binned file's name.
- **Delete permanently** also checks the site first, and refuses if something has used the file since. Nothing is deleted automatically, and binned files take up the same space until you delete them.
- Library entries that share a file, such as one per language, are binned and restored together.

```bash
wp media-manager bin add 123 124             # Move files to the bin
wp media-manager bin add --all --type=image  # Every image the last scan listed as unused
wp media-manager bin list
wp media-manager bin restore 123             # Or --all
wp media-manager bin delete 123              # Or --all. Can't be undone
```

Restore or delete everything in the bin before removing the plugin. Binned files are in `media-manager-bin` inside private storage, laid out like uploads.

#### Private files on multilingual sites

WPML and Polylang add a library entry for each language, usually all sharing one file. There's only one file to protect, so entries that share it are always private or public together, and always in the same private folder:

- Moving one language's entry into or out of a private folder moves the others too. The person doing it must be able to edit all of them.
- A language added after a file was made private is private from the start.
- A translation with a file of its own is separate. Move it as well if it should be private.

#### Private storage and deployments

Private folders and the bin both keep files in private storage, which is `private` in the project's root by default. With Deployer, or anything else that puts each release in a new folder, that folder must be shared between releases or **its files are lost when old releases are cleared**:

```php
add( 'shared_dirs', [ 'private' ] );
```

If files are already in the current release's `private` folder, copy them to `shared/private` on the server before deploying that change. Settings → Media Manager shows an error, and the bin is turned off, while the folder isn't shared.

### Extending detection

Both the scan and the warning shown before deleting media use these filters:

| Filter | Use it to |
|--------|-----------|
| `media_manager_usage_sources` | Add a `Usage\Source` that reads somewhere new. |
| `media_manager_attachment_usage` | Add or remove uses of one attachment. |
| `media_manager_usage_code_folders` | Search a plugin's files for hard-coded uploads. Default: the active theme and its parent. |
| `media_manager_usage_tables` | Change which other database tables a scan searches. |

A source must throw an exception if it can't read something. The scan then fails and the previous results are kept, rather than listing files as unused by mistake.

## Testing standard (eighteen73)

This plugin is the reference layout for other eighteen73 WordPress plugins.

### Layout

```
tests/
  php/           # WP_UnitTestCase integration (PHPUnit)
    bootstrap.php
    {Area}/test-*.php
  e2e/           # Playwright browser specs + global-setup.js
  fixtures/      # Seeds / helpers (not a suite)
src/**/*.test.js # Jest co-located with admin JS
```

### Runtimes

| Layer | Runner | Environment |
|-------|--------|-------------|
| PHP | PHPUnit + `WP_UnitTestCase` | Docker **wp-env** `tests-cli` |
| JS | Jest via `@wordpress/scripts` | Node only |
| E2E | Playwright + `@wordpress/e2e-test-utils-playwright` | wp-env **tests** site `http://localhost:8889` |

**Keep Docker wp-env** for PHP and E2E when the plugin needs MySQL, multisite, or real filesystem behavior (private media, shared network media).

**WordPress Playground** is complementary — demos, Blueprints, and PR previews — not a drop-in replacement for this plugin’s PHP/E2E suite:

```bash
npx @wp-playground/cli server --auto-mount
```

### Multisite note

- Development site (`:8888`) is multisite for shared-media work.
- Tests site (`:8889`) stays single-site at the wp-env layer so PHPUnit can install its own network via `WP_TESTS_MULTISITE` (avoids the known wp-env multisite + PHPUnit domain conflict).
- After changing [`.wp-env.json`](.wp-env.json), run `npm run env:destroy && npm run env:start`.

### Writing tests

- **PHP:** extend `WP_UnitTestCase`, name methods `test_*`, load the plugin from [`tests/php/bootstrap.php`](tests/php/bootstrap.php).
- **JS:** co-locate `*.test.js` next to the module; use Testing Library for components.
- **E2E:** import `{ test, expect }` from `@wordpress/e2e-test-utils-playwright`, use `admin.visitAdminPage()`, prefer role/label locators, add `data-testid` on plugin UI when needed.

## Changelog

### Unreleased

- **New:** Tools → Unused Media lists media that isn't used anywhere, with filters, CSV export, and a **Keep** option for files that should stay. Folders have a new option, **Never list these files as unused**.
- **New:** unused files can be moved to a bin, restored, or deleted permanently, from the same screen or with `wp media-manager bin`. See [The bin](#the-bin).
- **New:** Settings → Media Manager shows an error if private storage is inside a release folder that deployments replace. See [Private storage and deployments](#private-storage-and-deployments).
- **New:** WP-CLI commands to find unused media: `wp media-manager scan`, `unused` and `usage`. See [Finding unused media](#finding-unused-media). Results are stored in a new table, `{prefix}media_manager_usage`. Library entries that share a file, as WPML and Polylang create, are judged together.
- **Change:** the warning before deleting media now also covers ACF and other custom fields, term and user images, widgets, theme settings and uploads hard-coded in the theme. Posts in the Trash now count as a use, and are labelled. A bulk delete is checked in one pass instead of one file at a time.
- **Fix:** with WPML or Polylang active, making a file private left the public copy and its resized versions in uploads, still reachable at their old addresses, and other languages' entries stayed public. Every copy is now removed, entries that share a file move together, and a file isn't marked private if its public copy can't be deleted. Copies left by earlier versions are removed when the plugin updates, or when a private folder is saved. See [Private files on multilingual sites](#private-files-on-multilingual-sites).
- **Fix:** files made private now take their WebP and AVIF copies, and the originals of edited images, with them. These stayed public before.
- **Fix:** an upload to a private folder is refused if private storage isn't available. It was saved publicly and marked as private.
- **Fix:** new uploads can't take the same path as a private file, and a move that would overwrite another item's file is refused.
- **Fix:** going back to **All files** wasn't remembered, so the Media Library reopened the last folder instead.
- **Fix:** the warning no longer reports `photo.jpg` as in use because `photo-edited.jpg` is.
- **Fix:** permanently deleting a private file left the original in private storage. Only its resized copies were deleted. Originals left behind by earlier deletions aren't removed.
- **Fix:** folder names containing `&` (and other HTML entities) showed as `Delivery &amp; Returns` in the Folders UI: the attachment Folders metabox, the media modal's Folders field, the folder tree, the upload folder select and the folder dialog. Names are now decoded with `decodeEntities()` from `@wordpress/html-entities` once, when the folder tree is fetched, as core does. Stored term names are unchanged.
- **Fix:** generated folder names are compared with entities decoded, so `Delivery & Returns` and `Delivery &amp; Returns` count as the same name. Previously, re-saving a post whose title was stored unencoded could leave two sibling folders with the same name.
- **Change:** an orphaned folder (its source post was permanently deleted) no longer forces a `(#ID)` suffix on a live post's folder. The orphan gives up the name and becomes `Title (#deleted post ID)`, and its media are untouched. Sites already in that state are fixed the next time the live post is saved or opened in the editor.
- **Change:** orphaned folders are hidden from the assignment pickers (Folders checklist and upload folder select) unless the item is already in one. They still appear, badged, in the Media Library folder tree, where they can be tidied up or deleted.
- **Change:** generated folders are only created for published (and scheduled) posts. Drafts, private, pending and test pages no longer get one. Media uploaded to a draft are moved into its folder when it's first published, unless they're already in a folder. Change the statuses with the `media_manager_generated_folder_statuses` filter.
- **Change:** a folder whose post is no longer published (moved back to draft, made private or trashed) is kept with its media, and is hidden from the assignment pickers in the same way as orphaned folders. The folder tree and REST payloads include a new `is_inactive` flag.
- **New:** a warning before permanently deleting media that's in use. It lists where the file is used, then core's usual confirmation follows. It covers the attachment details modal, grid bulk select, list-view row and bulk actions, and the attachment edit screen. Detected uses: featured images, WooCommerce product galleries, content of posts, pages, templates, template parts and patterns (block IDs, `wp-image-N` classes, gallery shortcodes and file URLs), and the site icon, site logo and WooCommerce placeholder image. Add uses it can't see with the `media_manager_attachment_usage` filter. New endpoint: `GET media-manager/v1/usage?ids[]=…`.
- **Fix:** the "Sort by" select overflowed the folder toolbar on WordPress 7, especially in the media modal. The "Choose folder" select on Media › Add Media File spilled over the drop area's border.
- **Fix:** folder zip downloads are named `Delivery-Returns.zip` instead of `Delivery-amp-Returns.zip`.
- **Dev:** Jest now resolves every `react` import to the copy bundled with `@wordpress/element`, so components that use hooks can be rendered in unit tests.

## License

GPL-2.0-or-later
