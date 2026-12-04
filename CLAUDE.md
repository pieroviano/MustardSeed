# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

A WordPress site for **Mustard Seed**, a student-led Beta Club blog about adolescent mental health. It runs on **Local** (by Flywheel/WP Engine) at http://mustard-seed.local. [mustard-seed.md](mustard-seed.md) is the source brief for name, tagline, mission, values, the seven blog sections and the educational disclaimer. Keep site copy consistent with it. Content is for teenagers: keep the safe-messaging tone (no diagnosing, always point to trusted adults/counsellors/professionals, no invented helpline numbers).

There is no build step, package manager or test suite. All custom code is plain PHP, block markup (HTML) and CSS.

## Repository layout (allowlist)

The repo root is the Local site folder. [.gitignore](.gitignore) ignores everything except:

- `app/public/wp-content/themes/mustard-seed/`: block **child theme** of `twentytwentyfive` (parent is not tracked).
- `app/public/wp-content/plugins/mustard-seed-community/`: custom plugin.
- `conf/`: Local's nginx/PHP/MySQL config templates (`*.hbs`).

WordPress core, `wp-config.php`, uploads, other themes/plugins, `logs/` and `app/.envrc` are ignored. To track another custom plugin/theme, add a `!` rule mirroring the existing ones.

**Posts, pages, categories, the menu, users and options live in the database, not in git.**

## Running WP-CLI and PHP

Local's binaries are not on PATH by default. Either use Local's "Open site shell" (it sources `app/.envrc`), or call them directly (the site must be started in Local):

```bash
PHPDIR=~/.config/Local/lightning-services/php-8.2.29+0/bin/linux
RUN=~/.config/Local/run/dwHSJlWb1
LD_LIBRARY_PATH=$PHPDIR/shared-libs $PHPDIR/bin/php -c $RUN/conf/php/php.ini \
  -d mysqli.default_socket=$RUN/mysql/mysqld.sock \
  /opt/Local/resources/extraResources/bin/wp-cli/wp-cli.phar \
  --path="$HOME/Local Sites/mustard-seed/app/public" <wp command>
```

Wrap it in a script. Don't assign to `HOME` in the same shell, since the path depends on it. Lint PHP with the same binary: `$PHPDIR/bin/php -l <file>`.

Database: schema `local`, prefix `wp_`, user `root`/`root`. MySQL 8.4 listens on 127.0.0.1:10004, but `root` exists only as `root@localhost`, so **connect via the socket** `~/.config/Local/run/dwHSJlWb1/mysql/mysqld.sock`, not TCP. Outgoing mail is captured by Mailpit at http://localhost:10000 (API: `/api/v1/messages`).

## Architecture

### Child theme (`themes/mustard-seed`)
- `theme.json` overrides the parent palette **using the parent's slugs** (`base`, `contrast`, `accent-1`…`accent-6`) so parent patterns/styles pick up the brand colours (mustard `accent-1`, leaf green `accent-3`, etc.). Fonts (Literata headings, Manrope body) reference `file:./assets/fonts/...`, which resolve to the parent theme's font files.
- `style.css` is enqueued explicitly in `functions.php` (block themes don't load it automatically) and also added as editor style. Custom styling uses `ms-*` classes set via block `className`, not inline block styles.
- `templates/front-page.html`: the home page (hero, mission, seven section cards, latest-posts query, support box, closing message). `templates/single.html` puts the replies box (`ms-replies`, comment form `#respond`) directly after the post content, before post navigation, with a "Leave a reply" jump link in the byline. `parts/header.html` / `parts/footer.html` replace the parent's. Other templates (archive, home, page) come from the parent; archive/blog lists show full post content, so the comment form only appears on the single post page.
- Template files are the defaults: if someone edits them in **Appearance → Editor**, WordPress saves a `wp_template`/`wp_template_part` post in the DB that **overrides the file**. Check `wp post list --post_type=wp_template,wp_template_part` before assuming a file change will show.

### Community plugin (`plugins/mustard-seed-community`)
Single file, class `Mustard_Seed_Community`. Front-end membership with editorial approval:
- Shortcodes `[ms_login]`, `[ms_register]`, `[ms_submit_post]` render forms on the pages with slugs `log-in`, `join`, `write-a-post` (constants `PAGE_*`). `[ms_account_links]` is placed in `parts/header.html` via a shortcode block.
- Forms POST to their own page and are processed on `template_redirect` (field `ms_action`), then redirect back with `?ms_error=` / `?ms_done=` keys mapped in `messages()`. Nonces are named `ms_nonce`; the Join form has a honeypot field `ms_website`.
- Member posts are inserted with `post_status => 'pending'` (never published directly), content is converted from plain text to escaped paragraph blocks, and the admin is emailed. Allowed categories are all categories except the default (Uncategorized).
- Replies are normal comments; `comment_form_defaults` is filtered for the form's wording, the "reviewed before they appear" note and the log in/join prompt. Moderation relies on options: `comment_registration=1`, `comment_moderation=1`, `comment_previously_approved=0`, `users_can_register=1`, `default_role=subscriber`.
- `login_url` / `register_url` are filtered to the front-end pages **except in admin context**, so wp-admin keeps `wp-login.php`. Users without `edit_posts` get no admin bar and are redirected out of wp-admin.

### Hard-coded couplings
Changing any of these requires updating the others:
- Category slugs (`growing-up`, `mind-matters`, `kindness-matters`, `heart-connections`, `digital-balance`, `finding-hope`, `you-are-not-alone`) are linked as `/category/<slug>/` in `front-page.html` and `parts/footer.html`, and in the menu.
- Page slugs `about`, `blog` (posts page), `educational-disclaimer`, plus the plugin's three pages, are linked by path in theme files.
- The header's navigation block uses `"ref":4`, which is the `wp_navigation` post holding the menu (edit its content to change menu items).
- Reading settings: static front page = page "Home" (its content is empty; `front-page.html` renders everything), posts page = "Blog".

## Gotchas

- Setting `post_date` later than the current site time (UTC) makes WordPress save a post as `future` (scheduled), not `publish`.
- When testing logged-in flows with `wget`, it drops WordPress's path-scoped auth cookies (`/wp-admin`, `/wp-content/plugins`), so wp-admin checks look logged out. Use Python's `http.cookiejar` or a browser instead. Request `http://mustard-seed.local` directly (it resolves locally), not `127.0.0.1` with a Host header, or cookies won't follow redirects.
