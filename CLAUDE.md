# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Overview

This is a WordPress plugin called **JPKCom Simple Lang** - a lightweight solution for per-post language selection that overrides the site-wide language setting in the frontend. It allows content editors to display individual pages or posts in different languages without the complexity of full multilingual plugins.

**Requirements:**
- WordPress 7.0+
- PHP 8.3+
- At least one additional language pack installed (optional but recommended)

**Optional:**
- Oxygen Builder for conditional logic support

## Architecture

### Core Plugin Structure

The plugin uses a **modular file loader pattern** with override capabilities. The main file `jpkcom-simple-lang.php` orchestrates loading via `jpkcom_simplelang_locate_file()` which searches for files in this priority:

1. Child theme: `/wp-content/themes/your-child-theme/jpkcom-simple-lang/`
2. Parent theme: `/wp-content/themes/your-theme/jpkcom-simple-lang/`
3. MU plugin overrides: `/wp-content/mu-plugins/jpkcom-simple-lang-overrides/`
4. Plugin itself: `/wp-content/plugins/jpkcom-simple-lang/includes/`

This override system allows developers to customize any functional file without modifying the plugin.

### Plugin Modules

Five core modules loaded in `jpkcom-simple-lang.php`:

1. **admin-settings.php** - Settings page for post type activation
2. **meta-box.php** - Language selection meta box in post editor
3. **frontend-language.php** - Locale switching and HTML attribute override
4. **hreflang-translations.php** - Translation links meta box and hreflang tag generation
5. **oxygen-conditions.php** - Oxygen Builder conditional logic (optional)
6. **class-plugin-updater.php** - GitHub-based auto-updater with mandatory SHA256 verification (fail closed: a missing or unfetchable `checksum_sha256` aborts the update); the verified temp file is returned from `upgrader_pre_download`, so WordPress installs exactly the bytes that were hashed

### Admin Settings (`includes/admin-settings.php`)

Provides a settings page under **Settings → Simple Lang** for controlling which post types have language selection enabled.

**Key Functions:**
- `jpkcom_simplelang_settings_page()` - Renders the settings page
- `jpkcom_simplelang_sanitize_post_types()` - Validates and sanitizes post type selections
- `jpkcom_simplelang_enabled_post_types_field()` - Renders checkbox list of all public post types

**Settings Storage:**
- Option key: `jpkcom_simplelang_enabled_post_types`
- Option type: Array of post type names
- Default value: `['post', 'page']`

**Behavior:**
- Lists all public post types except `attachment` with checkboxes (`jpkcom_simplelang_get_available_post_types()`). WordPress fires no `save_post` for attachments, so both meta boxes were shown there and never saved; a stored `attachment` setting is ignored by the meta boxes
- Posts and Pages are enabled by default
- Unchecking a post type hides the meta box and disables frontend language override

### Meta Box (`includes/meta-box.php`)

Adds a "Frontend Language Select" dropdown to the post editor sidebar for enabled post types.

**Key Functions:**
- `jpkcom_simplelang_render_meta_box()` - Renders the language dropdown
- `jpkcom_simplelang_get_post_language()` - Retrieves the language set for a post

**Language Sources:**
- Uses `get_available_languages()` to fetch installed WordPress languages
- Uses `wp_get_available_translations()` for language names
- Always includes English (en_US) as an option

**Meta Storage:**
- Meta key: `_jpkcom_simplelang_language`
- Meta type: String (locale code like 'de_DE', 'fr_FR')
- Empty value = use site default language

**Security:**
- Nonce verification: `jpkcom_simplelang_nonce`
- Capability check: Uses post type's `edit_post` capability
- Locale validation: `jpkcom_simplelang_is_valid_locale()` — a whitelist against `get_available_languages()` plus `en_US`

> **Never validate locales with a regex here.** Until 1.2.9 this used `/^[a-z]{2,3}(_[A-Z]{2})?$/`, which rejects every WordPress variant locale — `de_DE_formal`, `nl_NL_formal`, `de_CH_informal`, `pt_PT_ao90`, `art_xemoji`. The meta box offered them, `save_post` dropped them with no `else` branch and no feedback, and this plugin ships a `de_DE_formal` translation of its own. A whitelist against the installed languages is stricter *and* complete, and it is the same list the dropdown is built from — so anything offered can also be saved.

**Missing language packs.** A language selected while its pack was installed stays in the post meta after the pack is removed. Two things follow from that:

- The stored locale is added back into the dropdown, labelled as missing. Without that it has no matching `<option>`, the browser falls back to the first one, and pressing Update silently clears the post's language — data loss without anyone touching the field.
- `admin_notices` warns on the edit screen, since the front end deliberately no longer pretends to switch (see the Frontend Language section) and nothing else would explain the missing effect.

### Frontend Language (`includes/frontend-language.php`)

Handles locale switching and HTML attribute modifications in the frontend.

**Key Functions:**
- `jpkcom_simplelang_get_current_language()` - Returns active frontend language
- `jpkcom_simplelang_get_bcp47()` - Converts a locale to a BCP 47 tag (`de_DE` → `de-DE`, `de_DE_formal` → `de-DE`). **Use this for markup.**
- `jpkcom_simplelang_get_language_code()` - Converts locale to bare language subtag (`de_DE` → `de`). Kept for backwards compatibility; it cannot tell `de-DE` from `de-AT`, which is why hreflang no longer uses it.

**Hooks Used:**

1. **`template_redirect` (priority 5)** - Switches locale before page rendering
   - Checks if current request is singular
   - Verifies post type is enabled
   - Retrieves post language meta
   - Calls `switch_to_locale()` and **bails out if it returns false**
   - Stores language in global: `$GLOBALS['jpkcom_simplelang_current_language']`

2. **`language_attributes` filter** - Modifies HTML `<html lang="">` attribute
   - Replaces the first `lang="…"` via `preg_replace_callback` (literal replacement)
   - Emits the full BCP 47 tag, so `de_DE` yields `lang="de-DE"`

3. **`wp_footer` (priority 999)** - Restores original locale after rendering
   - Calls `restore_previous_locale()`
   - Cleans up global variable

There is deliberately **no `locale` filter** any more. `switch_to_locale()` installs `WP_Locale_Switcher::filter_locale()` itself, so `get_locale()` already reports the switched locale; the plugin's own filter was redundant on success and actively wrong on failure. It also ran ahead of the core switcher (both priority 10, registered earlier), so a later `switch_to_locale()` by other code — sending mail in the visitor's language, for instance — could be overridden.

> **`switch_to_locale()` returns `false` in two different situations,** and both must be treated as "do not claim this language":
> - the language pack is not installed, and
> - the requested locale is already the active one.
>
> The second case means a page whose language equals the site language simply leaves WordPress' own output alone — which is correct, there is nothing to override.
>
> Measured before 1.2.9, with a page set to `fr_FR` and no French pack: the markup advertised `lang="fr"` and `hreflang="fr"` while the page served German content, and `wp_footer` called `restore_previous_locale()` for a switch that never happened.

**Language Cascade:**
1. Check for custom language in post meta
2. If found, switch locale for entire request
3. All WordPress functions respect the new locale (date formats, translations, etc.)
4. Theme and plugin translations load in selected language
5. Locale restored after page rendering completes

### Hreflang Translations (`includes/hreflang-translations.php`)

Handles bidirectional translation linking between posts and automatic hreflang meta tag generation for SEO.

**Key Functions:**
- `jpkcom_simplelang_get_site_default_locale()` - Returns site default locale from WPLANG option
- `jpkcom_simplelang_get_language_name()` - Converts locale to native language name
- `jpkcom_simplelang_group_posts_by_language()` - Groups posts by their language for meta box display
- `jpkcom_simplelang_validate_translations()` - Prevents duplicate languages in translation sets
- `jpkcom_simplelang_sync_translations()` - Creates complete translation sets with bidirectional links
- `jpkcom_simplelang_output_hreflang_tags()` - Generates `<link rel="alternate" hreflang="">` tags

**Meta Storage:**
- Meta key: `_jpkcom_simplelang_translations`
- Meta type: Multiple integer values (post IDs)
- Storage method: WordPress native multiple meta entries with same key
- Example: Post 1 links to [2, 3] = two separate meta rows with values 2 and 3

**Security:**
- Nonce verification: `jpkcom_simplelang_translations_nonce`
- Capability check: Uses post type's `edit_post` capability
- Post ID sanitization: `absint()` on all post IDs; a new link is accepted only to an existing post of an enabled type in an offered status
- Per target: links of a post the user may not edit are only ever added (see "Rights" below)
- Autosave check: Skips on `DOING_AUTOSAVE`

**Hooks Used:**

1. **`add_meta_boxes` (priority 10)** - Registers "Translation Links" meta box
   - Renders multi-select dropdown grouped by language using `<optgroup>`
   - Lists all posts of the same post type (except current), up to a limit; see "Size of the meta box"
   - Lists every linked post whatever its status, labelled with the status; without `read_post` only a neutral label
   - Loads `assets/translation-links.js`

2. **`save_post` (priority 10, 2 params)** - Handles translation link saving
   - `jpkcom_simplelang_read_translation_form()` turns the form into selected and explicitly removed posts
   - Calls `jpkcom_simplelang_sync_translations()` with the user's edit rights as `$can_edit`

3. **`wp_head` (priority 1)** - Outputs hreflang tags in HTML `<head>`
   - Only on singular pages with enabled post types
   - Requires at least one translation link to output tags

4. **`wp_ajax_jpkcom_simplelang_translation_box`** - Answers the meta box script: options for a search term, or the current content of the box

#### hreflang values are BCP 47, not bare language subtags

Up to 1.2.8 the tags came from `jpkcom_simplelang_get_language_code()`, i.e. only the part before the underscore. A `de_DE` and a `de_AT` version therefore both emitted `hreflang="de"` — the same value for two different URLs, which makes the whole annotation ambiguous. Regional variants are precisely the case hreflang exists for, so this broke the plugin's main purpose while looking fine on a `de` + `en` site.

Measured on a live instance before the fix:

```html
<link rel="alternate" hreflang="de" href=".../sl-probe-de/" />
<link rel="alternate" hreflang="de" href=".../sl-probe-de-formal/" />
```

Since 1.2.9 the entries are keyed by BCP 47 tag, so two versions resolving to the same tag — two `de_DE` posts, or `de_DE` plus `de_DE_formal` — contribute one entry rather than a contradictory pair. First one wins.

#### x-default

`x-default` points at the version in the site's default language (`WPLANG`), which is the page to serve when none of the declared languages matches the visitor. It is emitted **in addition** to that version's own tag, and omitted entirely when no version carries the default language — better no annotation than a guess.

The match is made on the **BCP 47 tag, not the raw locale**. That detail was found by testing: on a `de_DE` site whose German page is set to `de_DE_formal`, comparing raw locales produced no `x-default` at all, because `de_DE_formal !== de_DE`. Both map to `de-DE`, so the tag comparison is the right one.
   - Calls `jpkcom_simplelang_output_hreflang_tags()`

**Translation Set Sync Logic:**

The sync function creates a **complete translation set** where every post links to all others:

```
Example: Post 1 (DE) linked to [2 (EN), 3 (FR)]

Result after sync:
- Post 1: [2, 3]
- Post 2: [1, 3]  (automatically updated)
- Post 3: [1, 2]  (automatically updated)
```

`jpkcom_simplelang_resolve_translation_set()` decides (reads only), `jpkcom_simplelang_sync_translations()` writes. A **set** is what is connected through *mutual* links. Rules, in this order (since 1.4.0):

1. **An explicit removal wins.** The post leaves the set for all members; the others stay linked.
2. **One post per language** (compared on the raw locale, so `de_DE` and `de_DE_formal` may coexist). The saved post counts first: if its language changed to one another member has, that member leaves. A newly selected post whose language is taken is refused; the existing link stays.
3. **Only offered statuses hold a language** (`jpkcom_simplelang_holds_language()`: publish, draft, pending, future). A private or trashed member never blocks a new post; see "Replaced posts" below.
4. **A selected post brings its whole set.** If the two sets share a language, only the selected post changes over and the rest of its old set stays together. Before 1.4.0 the selected post's links were overwritten, which left its old partners with one-way links.
5. **One-way links** (left behind by older versions, or by imports) are completed if the languages allow it and left alone otherwise. An unchanged save therefore never takes a post out of an intact set.

**Rights.** Links of a post the user may not edit are only added to. A post leaves a set only if the user may edit it and every remaining member that links to it (`jpkcom_simplelang_get_removable()`); the same holds for the partners a selected post would leave behind. Refusing every link to a foreign post would have broken the normal case of an author translating somebody else's article. A post may join one foreign set, but it does not connect two of them: otherwise a contributor's draft that links to two published posts would make these name each other as translations. The exception is a link that already exists between a foreign post of one side and a foreign post of the other: these are no strangers, and without it an author could not complete a set that 1.3.4 broke. The check is repeated in the place where links are deleted, because the set grows after `jpkcom_simplelang_get_removable()` has looked at it.

**Replaced posts.** A private or trashed member gives way to a newly selected post of its language. It leaves the set if the user may take it out. Otherwise it *stands aside*: not a single link of it changes, but nobody is linked to it any more, and it keeps no other member from leaving. There is no extra meta for this. The state is read from the links (`jpkcom_simplelang_get_replaced()`): two members of one language **without a link between them** are the old and the new post. If both hold the language again, because the old one was restored, **the replacement wins**, which is the one the other members linked to later. So the order of the meta rows carries meaning; `jpkcom_simplelang_sync_translations()` corrects it where needed. Decided this way because a page that comes back must not silently change the annotation of live pages; removing the replacement from the set brings the old post back in.

- The emitter applies the same rule (`jpkcom_simplelang_drop_replaced_versions()`), so all pages agree: the replaced page prints nothing, the others name the replacement. A partner that names another post for this page's language is left out as well. Costs one query, and only when a partner links to a post this page does not link to. Two posts of one language that *are* linked (a language changed later) still follow "first one wins".
- An unchanged save never takes a replaced post out. Saving the replaced post itself can only remove its own links.
- The set walk ends at a post that holds no language or was replaced. Its old links may lead into the set its partner has left, and the two sets would be merged.
- Locked options are not part of `..._linked`: a browser does not submit a disabled option, and several removals that are refused one by one may be allowed together.

**Refused posts.** The resolver returns a reason per refused post (`language`, `foreign`, `set`), the save handler keeps them for five minutes in a transient per post and user, and the box shows one sentence per reason. The transient is **not** deleted when shown: in the block editor the browser follows the redirect of the meta box request and renders the whole edit screen unseen before the script asks for the box. The next save replaces or deletes it. A linked post of the same language (the language was changed and the other post may not be taken out) is named by `jpkcom_simplelang_render_same_language()`, read from the current state, not from the transient.

**What counts as removed.** The block editor renders the meta box once and submits the same form on every save. "Linked but not submitted" is therefore not a removal: the set may have grown in the meantime. The form carries the removable links it was rendered with (`..._linked`), the script records deselected options (`..._removed`), and only those are removals. A linked post that was not offered keeps its link. After a save the script replaces the box with the stored state.

**The hreflang query** (`jpkcom_simplelang_get_translation_posts()`) needs `ignore_sticky_posts`: a query with only `post__in` counts as `is_home` on the front end, and WordPress then puts every sticky post in front of the result. Measured before 1.4.0: one sticky post took over the default language and `x-default` on every linked page. It passes the types of the requested posts instead of `any`, which leaves out types with `exclude_from_search`.

**Size of the meta box.** WP_Query returns IDs only; title, status and language come from one joined query. Not the meta API: with its cache it loads all meta of all posts, without it it costs a query per post. Above `jpkcom_simplelang_translation_list_limit` (1,000) the box lists the newest 100 posts plus the linked ones and offers a search over admin-ajax. Without JavaScript only the listed posts can be selected; saving keeps the rest. Measured on WordPress 7.2 with 20,000 posts of 5,000 characters: 1.3.4 dies at 256 MB, 1.4.0 renders the edit screen with a peak of 8 MB; the full list (raised limit) costs 16 MB and 878 KB of HTML.

**Hreflang Output:**

Tags are generated for all posts in the translation set:

```html
<link rel="alternate" hreflang="de" href="https://example.com/german-page/" />
<link rel="alternate" hreflang="en" href="https://example.com/english-page/" />
<link rel="alternate" hreflang="fr" href="https://example.com/french-page/" />
```

**Hreflang Features:**
- Self-referencing tags included (SEO best practice)
- Only published posts appear in tags
- Deduplicated post IDs
- Sorted by language code for deterministic output
- Uses `jpkcom_simplelang_get_bcp47()` from frontend-language.php
- Single query for all posts (prevents N+1 problem)
- HTML comments for debugging

**Edge Cases Handled:**

1. **Orphaned links:** WordPress deletes the meta of a deleted post, but not the links other posts hold to it; those are ignored everywhere and removed on the next save of a set member
2. **Draft posts:** Only published posts in hreflang output
3. **Duplicate languages:** A set takes one post per language; a duplicate the user has no right to remove stays and is reported by the ability
4. **Circular references:** Not a problem - all posts show all versions
5. **Default language detection:** Uses `jpkcom_simplelang_get_site_default_locale()` instead of `get_locale()` to avoid issues with `switch_to_locale()`
6. **Type casting:** All post IDs cast to integers for proper array comparisons

**Performance:**
- Meta box: two WP_Query runs for IDs plus one joined query per 1,000 listed posts
- Save: one query per set member for posts linking to it, writes only for links that change
- Frontend: 2 queries (get meta, get posts in single query), one more for a set with a replaced post or one-way links
- WordPress object cache handles meta caching automatically

**UI/UX:**
- Multi-select dropdown with `<optgroup>` for language grouping
- Shows post title and status
- Help text explains Ctrl/Cmd multi-select
- Counter shows number of linked translations
- Empty state message when no posts available

### Oxygen Builder Integration (`includes/oxygen-conditions.php`)

Provides three custom conditions for Oxygen Builder if `oxygen_vsb_register_condition()` function exists.

**Conditions:**

1. **"Post Language Is"** - Check if post has specific language
   - Function: `jpkcom_simplelang_post_language_is($language_code)`
   - Values: `jpkcom_simplelang_post_language_is_values()` (all available languages)
   - Use case: Show German-specific content only on German pages

2. **"Post Has Custom Language"** - Check if post has any custom language set
   - Function: `jpkcom_simplelang_has_custom_language()`
   - Values: None (boolean condition)
   - Use case: Show language indicator badge

3. **"Post Uses Default Language"** - Check if post uses site default
   - Function: `jpkcom_simplelang_uses_default_language()`
   - Values: None (boolean condition)
   - Use case: Show default language navigation

**Registration:**
- Hook: `init` (priority 20)
- Checks: `if ( ! function_exists( 'oxygen_vsb_register_condition' ) )` before registering
- All conditions work only on singular pages (`is_singular()`)

## Abilities API (since 1.3.0)

`includes/abilities.php` registers two read-only abilities in the `jpkcom-content` category the
sibling JPKCom content plugins share. Loaded last in the module list, because it reads through the
modules above rather than restating them.

| Ability | Answers |
|---|---|
| `jpkcom-simple-lang/list-languages` | Enabled post types, the site default, installed packs, and which locales published posts carry |
| `jpkcom-simple-lang/check-translation-sets` | The sets whose hreflang comes out incomplete, and why |

### What the check is for

The emitter keys entries by BCP 47 tag and keeps the **first per tag**. Two versions resolving to
one tag — two `de_DE` posts, or `de_DE` plus `de_DE_formal` — therefore contribute one entry and the
other URL is annotated nowhere. That is deliberate and documented above; what it is not is visible.
Nothing in the editor says a page was left out. This ability is what makes it visible.

Same for a set with no version in the site default language: no `x-default` is emitted, on purpose,
and silently.

**Every finding is derived from what the emitter does, not from an opinion about what it should do:**

- A member with **no language of its own is read as the site default**, so it collides with an
  explicit member in that language rather than being ignored. Treating it as "no language" would
  miss exactly those collisions.
- Comparison is on the **BCP 47 tag**, never the raw locale. `de_DE` and `de_DE_formal` are two
  locales and one tag; comparing locales would miss the collision this exists to surface.
- A collision reports **no winner.** Which version keeps its entry depends on the order the posts
  come back in, which this ability does not control, so naming one would be a claim it cannot
  support. It reports the tag, the members sharing it, and `emitted: 1`.

### Deliberately not a finding

An unpublished member alone does not put a set in the report. A draft translation is the ordinary
state of work in progress, and a report that flags every unfinished translation stops being read —
the same cost as a guard with false positives. It stays in `issues` when the set qualifies on
something else, because it explains a tag count below the member count.

Missing links to a replaced post (see "Replaced posts") are not reported as `one_way_link`; they are
intended. If the replaced post is published again, the `tag_collision` of the set names it.

### Verified against the markup, not against intent

Four fixture sets on a WPML-free 7.0.3 instance: the real emitter's output captured, its tags
counted, and compared with what the ability reports. Zero disagreements, `tags_emitted` matching the
markup in every case, and the collision set producing **two tags for three published members** — the
case this exists to surface.

> **Do not measure this on an instance with WPML active.** `posts.ddev.site` has it, and WPML filters
> `get_permalink()` among other things, so what you would be measuring is not this plugin. Use
> `jobs.ddev.site`, which is 7.0.3 and WPML-free.

> **`global $x` in a `wp eval-file` helper does not reach the top-level variable** — the file is
> evaluated inside a function scope. A cleanup loop written that way runs over an empty array and
> leaves every fixture behind. Collect leftovers by a title pattern instead.

### Exposure

Default capability **`edit_posts`**, not `read`: this reports an editorial and SEO condition and
names unpublished and deleted posts while doing so. `JPKCOM_SIMPLELANG_ABILITIES = false` in
`wp-config.php` suppresses registration; `jpkcom_simplelang_ability_capability` and
`jpkcom_simplelang_ability_meta` narrow it further.

**`required_capabilities` (WordPress 7.2, since 1.3.4).** The registration loop also declares the capability as `required_capabilities`: `jpkcom_simplelang_ability_required_capabilities()` returns `[ jpkcom_simplelang_ability_capability_name() ]`, the same filtered value the permission callback checks. Core checks each declared capability with `current_user_can()` before the permission callback, which stays; on a missing one `wp_ability_permission_result` receives `false`. The REST list and `wp_get_abilities()` accept `has_required_capabilities=true` and then return only what the current user may run, and every REST item carries a `required_capabilities` field.

- **Read once, at registration.** The registry initialises at the earliest during `init`, so a filter callback added in a plugin file or a theme's `functions.php` counts. One added later still reaches the permission callback and can narrow the capability there, but it cannot loosen it below the declared one, because core checks both.
- **Only on 7.2.** Gated on `method_exists( 'WP_Ability', 'get_required_capabilities' )`. On 7.0 and 7.1 `WP_Ability` reports the unknown property through `_doing_it_wrong()` (measured on 7.0.3 and 7.1.5: the notice comes, the ability still registers), so nothing is declared there.
- **A blank capability declares nothing.** Core throws on a list that holds an empty or whitespace-only string, and the whole registration would fail; the permission callback still refuses everyone in that case.
- Tests: `tests/test-required-capabilities.php` runs in three processes (no `WP_Ability`, the 7.1 shape, the 7.2 shape) and asserts, for every filter value, that the declared list is exactly the capability the permission check asks `current_user_can()` for. Red against 1.3.3. Measured on 7.2-RC6 with a subscriber, contributor, author and administrator: the `has_required_capabilities` list, the REST list and the set the plugin's own permission callback allows were identical for every role; on 7.0.3 the plugin registers without `_doing_it_wrong()`.

The set scan is capped at `JPKCOM_SIMPLELANG_ABILITY_SCAN_LIMIT` linked posts and reports
`scan_truncated` when it hits the cap — an answer that stopped early while looking complete is the
worse failure.

> **The Abilities API messages stay English, in every language.** All 43 catalogue entries from
> `includes/abilities.php` are untranslated on purpose — they are read by MCP clients and agents, and
> their wording is the feature. Do not read an empty `msgstr` there as a backlog.

## Development Workflow

### Adding New Features

1. Create new file in `includes/` directory
2. Add file to module loader in `jpkcom-simple-lang.php`
3. Use WordPress hooks (actions/filters) for integration
4. Follow existing code style (strict types, named parameters)
5. Add comprehensive PHPDoc comments

### Modifying Existing Features

1. Check if file exists in override locations first
2. Prefer editing via override system rather than modifying plugin files
3. Use filters to extend functionality when possible

### Testing Language Selection

1. Install additional languages: Settings → General → Site Language
2. Enable post type: Settings → Simple Lang
3. Edit a post and select language from dropdown
4. Save and view in frontend
5. Verify HTML lang attribute and translations

## Version Management

Version numbers appear in five places and must be kept in sync:

- `jpkcom-simple-lang.php` — header `Version:`
- `jpkcom-simple-lang.php` — header `Stable tag:`
- `jpkcom-simple-lang.php` — `JPKCOM_SIMPLELANG_VERSION`
- `phpdoc.xml` — `<version number="…">`
- `README.md` — `**Version:**`, `**Stable tag:**`, plus a new `### x.y.z` changelog block

## Release Process

**Actions are pinned to commit SHAs.** Every `uses:` line in `.github/workflows/` references a 40-character commit SHA instead of a tag (`@v4`), with the version as a trailing comment. A tag is a movable pointer and can be repointed; a SHA cannot. Since the release workflow builds the plugin ZIP **and** the SHA256 checksum the auto-updater trusts, a compromised action would ship a tampered ZIP together with a matching checksum — the checksum secures the transport, the pinning secures the build. `.github/dependabot.yml` keeps the pins current weekly in one combined PR; when updating, always change the SHA *and* the version comment together.

**CI** (`.github/workflows/ci.yml`) runs on every pull request *and* on every push to `main` — a required status check only covers pull requests, so a direct push with bypass rights would otherwise skip the checks entirely. It runs `php -l` over all PHP files; flags invalid named arguments to internal PHP functions (catches `sprintf(format:, values:)` → `ArgumentCountError`, which `php -l` does not see); validates the YAML of every `.github` file; asserts every action is pinned to a 40-character commit SHA; and executes `tests/test-*.php` where present. It also checks that the version is the same everywhere (`.github/check-versions.sh`, identical in every JPKCom plugin). **A tag is built only after these checks:** `release.yml` calls this workflow first (`workflow_call`), and its build stops before anything is published unless the tag equals all version places and the changelog has no "unreleased" heading left. **Everything is built and checked before anything is published:** `.github/release-manifest.py` reads the metadata only above the first `## ` heading of `README.md`, writes all JSON with `json.dumps()` and compares the finished manifest with the tag and the ZIP; only the upload and the deployment follow. Until December 2026 the manifest was put together as text after the release was public, and one double quote in a `**Word:** text` line anywhere in the README would have left a public version that no site is ever offered. If the upload or the deployment fails, "Re-run failed jobs" on that run completes the release, no new version needed: the same commit gives the same ZIP and checksum. Do that only for the newest tag; the run of an older one would deploy the older manifest. Covered by `tests/test-release-checks.php`, identical in every JPKCom plugin.

**Dependabot auto-merge** (`.github/workflows/dependabot-auto-merge.yml`) merges only `semver-patch` and `semver-minor`, and only PRs from `dependabot[bot]` in this repo — never from forks. Major updates get a comment and stay manual. Two repo settings are prerequisites, otherwise this is useless or outright dangerous: "Allow auto-merge" must be enabled, and branch protection must list `CI / Lint & Guards` as a **required status check** — without it `gh pr merge --auto` merges *immediately*, since there is nothing left to wait for. Together with `cooldown: default-days: 7` no action release is adopted during its first week.

**Releasing.** Bump the five version locations, add the changelog block, commit, then push a `v*` tag — that tag push is the only trigger. `.github/workflows/release.yml` creates the GitHub release itself; do **not** create it by hand first. Pipeline: README metadata via Pandoc → slug-named ZIP (excludes `.git`, `.github`, `.claude`, `CLAUDE.md`, `tests`, `tools`, `phpdoc.xml`, `docs`, build artefacts) → SHA256 → `plugin_jpkcom-simple-lang.json` manifest → PHPDoc → check of the finished manifest against the tag and the ZIP → upload ZIP + `.sha256` → deploy to `gh-pages`. The documentation page (`index.html` there) is README.md through `.github/docs-page.html` and `.github/docs-page.lua`, styled by [JPKCSS](https://jpkcom.github.io/jpkcss/); both files are identical in every JPKCom plugin.

The manifest's `checksum_sha256` is what the updater verifies on every update, so ZIP and manifest must come from the same run — which is why the manifest is only rebuilt on a tag push.

## Common Patterns

### Accessing Current Language

```php
// In frontend template
$language = jpkcom_simplelang_get_current_language();
if ( $language ) {
    echo 'Page is in: ' . $language;
}
```

### Checking Post Language in Template

```php
// Get specific post's language
$post_language = jpkcom_simplelang_get_post_language( $post_id );

if ( $post_language === 'de_DE' ) {
    // Show German-specific content
}
```

### Adding Custom Language Logic

```php
// Use the locale filter
add_filter( 'locale', function( $locale ) {
    // Custom logic here
    return $locale;
}, 100 ); // High priority to run after plugin
```

### Working with Translation Links (since 1.1.0)

```php
// Get all translation links for a post
$translation_ids = get_post_meta( $post_id, '_jpkcom_simplelang_translations', false );

// Check if post has any translations
if ( ! empty( $translation_ids ) ) {
    echo 'This post has ' . count( $translation_ids ) . ' translations';
}

// Get translation posts (only published)
$translations = jpkcom_simplelang_get_translation_posts( $translation_ids );

foreach ( $translations as $translation ) {
    $lang = jpkcom_simplelang_get_post_language( $translation->ID );
    $lang_code = jpkcom_simplelang_get_language_code( $lang );
    echo '<a href="' . get_permalink( $translation->ID ) . '" hreflang="' . $lang_code . '">';
    echo get_the_title( $translation->ID );
    echo '</a>';
}
```

### Overriding Plugin Files

Create a directory in your theme:
```
wp-content/themes/your-theme/jpkcom-simple-lang/admin-settings.php
```

The plugin will load your file instead of its own.

## Code Style

### PHP Requirements

- **Version:** PHP 8.3+
- **Strict Types:** Every file starts with `declare(strict_types=1);`
- **Type Hints:** All parameters and return types explicitly declared
- **Named Parameters:** Used for WordPress functions where applicable

### Naming Conventions

- **Plugin constants:** `JPKCOM_SIMPLELANG_*` (all caps with underscores)
- **Functions:** `jpkcom_simplelang_*` (lowercase with underscores)
- **File names:** `kebab-case.php` (lowercase with hyphens)
- **Meta keys:** `_jpkcom_simplelang_*` (leading underscore for private meta)
- **Option keys:** `jpkcom_simplelang_*` (no leading underscore)
- **CSS classes:** `jpkcom-simplelang-*` (lowercase with hyphens)

### File and Function Conventions

Every file opens with a PHPDoc file block (`@package JPKCom_Simple_Lang`, `@since`), then `declare(strict_types=1);`, then an `ABSPATH` guard. Every function carries a docblock with `@since`, typed `@param`s and `@return`. Standard WordPress sanitising/escaping and nonce plus capability checks apply — see the existing files for the house style rather than a template here.

## Plugin Constants

Defined in `jpkcom-simple-lang.php`:

- `JPKCOM_SIMPLELANG_VERSION` - Plugin version (e.g., '1.0.0')
- `JPKCOM_SIMPLELANG_BASENAME` - Plugin basename from `plugin_basename()`
- `JPKCOM_SIMPLELANG_PLUGIN_PATH` - Absolute path to plugin directory
- `JPKCOM_SIMPLELANG_PLUGIN_URL` - URL to plugin directory

Usage:
```php
$file = JPKCOM_SIMPLELANG_PLUGIN_PATH . 'includes/file.php';
$url = JPKCOM_SIMPLELANG_PLUGIN_URL . 'assets/css/styles.css';
```

## Key Functions Reference

### Public API

- `jpkcom_simplelang_get_post_language( ?int $post_id = null ): ?string`
  - Get the language set for a post
  - Returns locale code or null if using default

- `jpkcom_simplelang_get_current_language(): ?string`
  - Get the currently active frontend language
  - Only works in frontend after locale switch

- `jpkcom_simplelang_get_language_code( string $locale ): string`
  - Convert locale (de_DE) to language code (de)

- `jpkcom_simplelang_get_site_default_locale(): string`
  - Get the site's default locale from WPLANG option
  - Ignores any temporary locale switches from `switch_to_locale()`
  - Returns 'en_US' if WPLANG is empty

### Translation Functions (since 1.1.0)

- `jpkcom_simplelang_get_language_name( string $locale ): string`
  - Convert locale code to native language name
  - Uses `wp_get_available_translations()` for translation data

- `jpkcom_simplelang_group_posts_by_language( array $query_args ): array`
  - Group posts by their language for meta box display
  - Returns associative array: `$locale => $posts[]`; the posts carry ID, title, status and type only (since 1.4.0)

- `jpkcom_simplelang_validate_translations( int $post_id, array $translation_ids ): array`
  - Validate translation links to prevent duplicate languages
  - Returns filtered array of valid translation post IDs
  - Not used by the plugin itself since 1.4.0 (the sync applies the rule); kept as public API

- `jpkcom_simplelang_sync_translations( int $post_id, array $new_translations, ?array $removed = null, ?callable $can_edit = null ): array`
  - Sync translation links bidirectionally across all posts in set
  - Returns the refused posts with the reason (since 1.4.0)
  - With two arguments: every current link missing from `$new_translations` is a removal, no restriction by rights
  - Creates complete translation set where all posts link to all others
  - Uses static flag to prevent infinite loops

- `jpkcom_simplelang_get_translation_posts( array $post_ids ): array`
  - Fetch multiple posts in single query (prevents N+1)
  - Only returns published posts of viewable types, never one that was not requested

- `jpkcom_simplelang_output_hreflang_tags( int $post_id, array $translation_ids ): void`
  - Generate and output hreflang link tags in HTML head
  - Includes self-referencing tags and all linked translations

### Internal Functions

- `jpkcom_simplelang_locate_file( string $filename ): ?string`
  - Locate a file with override support
  - Returns full path or null

- `jpkcom_simplelang_sanitize_post_types( ?array $value ): array`
  - Sanitize post type settings
  - Validates against available post types

## Settings and Options

### Plugin Options

**`jpkcom_simplelang_enabled_post_types`**
- Type: Array
- Default: `['post', 'page']`
- Description: Post types with language selection enabled

### Post Meta

**`_jpkcom_simplelang_language`**
- Type: String
- Format: Locale code (e.g., 'de_DE', 'fr_FR')
- Description: Selected language for the post
- Empty/null = use site default

**`_jpkcom_simplelang_translations`** (since 1.1.0)
- Type: Multiple integer values (post IDs)
- Storage: WordPress native multiple meta entries with same key
- Description: Post IDs of linked translation posts
- Example: Post 1 links to [2, 3] creates two meta rows with values 2 and 3
- Bidirectional: All posts in a translation set link to all others

## Filters

### Available Filters

**`jpkcom_simplelang_file_paths`**
- Modify file search paths for template overrides
- Parameters: `$paths` (array), `$filename` (string)
- Usage:
  ```php
  add_filter( 'jpkcom_simplelang_file_paths', function( $paths, $filename ) {
      $paths[] = '/custom/path/' . $filename;
      return $paths;
  }, 10, 2 );
  ```

**`jpkcom_simplelang_translation_list_limit`** (since 1.4.0)
- Number of posts the "Translation Links" meta box lists before it switches to the search field
- Parameters: `$limit` (int, default 1000), `$post_type` (string)

**`locale`** (WordPress core filter)
- The plugin uses this filter to override the locale
- Your code can hook in at priority 100+ to run after the plugin

**`language_attributes`** (WordPress core filter)
- The plugin uses this to modify HTML lang attribute
- Hook at priority 20+ to modify after the plugin

## Translation & Localization

### Text Domain

- Text domain: `jpkcom-simple-lang`
- Domain path: `/languages`

### Translation Files

Located in `languages/` directory:
- `.pot` - Template file for translations
- `.po` - Editable translation files (e.g., `de_DE.po`)
- `.mo` - Compiled translation files (e.g., `de_DE.mo`)
- `.l10n.php` - PHP array format (WordPress 6.5+)

### String Translation

All user-facing strings use WordPress translation functions:

```php
__( 'Text', 'jpkcom-simple-lang' )               // Return translated
_e( 'Text', 'jpkcom-simple-lang' )               // Echo translated
esc_html__( 'Text', 'jpkcom-simple-lang' )       // Return escaped HTML
esc_html_e( 'Text', 'jpkcom-simple-lang' )       // Echo escaped HTML
esc_attr__( 'Text', 'jpkcom-simple-lang' )       // Return escaped attribute
```

### Generating Translation Files

Using WP-CLI:
```bash
wp i18n make-pot . languages/jpkcom-simple-lang.pot
```

## Debugging

### Debug Mode

The plugin respects WordPress debug constants:

```php
define('WP_DEBUG', true);
define('WP_DEBUG_LOG', true);
define('WP_DEBUG_DISPLAY', false);
```

Debug messages go to `/wp-content/debug.log` when enabled.

### Plugin Updater: family updates

**Family updates (updater 1.5.0).** WordPress only runs the code of active plugins, so the updater copy inside an inactive JPKCom plugin never runs and that plugin was never offered an update. Since 1.5.0 every copy registers in a shared registry (`$GLOBALS['jpkcom_git_updater_registry']`); the copy with the highest `UPDATER_VERSION` is elected leader (ties: the first registered) and serves every installed JPKCom plugin, active or inactive. A plugin counts as JPKCom when its Plugin URI is `https://github.com/JPKCom/<slug>` and it sits in the canonical `<slug>/<slug>.php` layout. The leader provides the update rows with icons, "View details" and the SHA-256 gate (`upgrader_pre_download` at priority `PHP_INT_MAX - 100`, which also hashes a package an earlier filter supplied instead of trusting it). All other 1.5+ copies stay passive; a plugin whose pre-1.5 copy is loaded keeps serving itself and the leader leaves it alone.
- Package URLs are removed before the update transient is stored (`pre_set_site_transient_update_plugins`) and re-injected on read. A request in which no 1.5+ copy is loaded therefore finds an empty package and core refuses the update ("Update package not available") instead of installing an unverified ZIP.
- Version-control checkouts (`.git`, `.svn`, `.hg`, `.bzr` as a directory **or a file** - in a Git worktree or submodule `.git` is a file; since updater 1.5.1, like WordPress 7.2's automatic updater; only the plugin's own directory, not its parents; core's `automatic_updates_is_vcs_checkout` filter applies) and renamed folders (e.g. `<slug>-main`) are told about a new release but never get a package (core shows "Automatic update is unavailable for this plugin", and the gate refuses an update through a stale row with core's `no_package` error): an update would wipe the working tree, or unpack into `<slug>/` and orphan the active plugin.
- Installs without a plugin name (`wp plugin install <url>`, the details modal) are claimed by the asset's file name `<slug>.zip`, as in 1.4, so every URL GitHub serves for a release asset (`releases/latest/download/`, any case, `www.`, `http`, a query string) must match the manifest checksum.
- Manifests are fetched while rendering update data only for users with `update_plugins`, in cron and in WP-CLI; an interactive request fetches at most 5 uncached manifests, and a host breaker (`jpk_git_update_host_fail`, 15 min) stops further reads after a transport error, a 429/5xx or a fetch slower than 3 s. Installs, updates and the details modal always may fetch: since 1.5.2 also within the hour after a failed fetch (`…_fail` holds back reads only), and an unreachable manifest is reported neutrally, not as a security problem. Core deletes the stored update data after a failed update, too, so a second click would find no row and answer "The plugin is at the latest version", and `wp plugin update <plugin>` "already updated"; for the plugin an update request or that command names (`is_update_requested()`; not `--all`, `--dry-run`, `--version`) the read may therefore ask like an action, and without an answer it adds a row without package for this request only. After an action got no answer from the host, the rest of that request does not ask again. The manifest cache (`jpk_git_update_<md5(slug)>`, shared with older copies) lives 24–30 h, spread per plugin.
- Multisite: at least one JPKCom plugin with updater 1.5+ must be network-active or active on the main site. A plugin that is active only on a subsite cannot serve updates (nothing is offered; nothing unverified is installed).
- **No DNS lookup outside a real request (1.5.2).** `wp_http_validate_url()` calls `gethostbyname()`, which PHP does not cache; the constructor used it in every request, so ten plugins cost ten lookups per page view and about 10 s each with a dead resolver, and then no copy registered - no checksum gate either. The constructor compares the manifest URL with `https://jpkcom.github.io/<slug>/plugin_<slug>.json` as text; package, banner and icon URLs are checked by pattern. The resolved address is still checked by `wp_safe_remote_get()` and `download_url()` at the moment of the request. Do not bring `wp_http_validate_url()` back into the class.
- **"Check again" (1.5.2)** (`load-update-core.php` with `force-check=1`, `update_plugins`, at most once a minute because the link has no nonce) lifts the failure markers and replaces every member's cached manifest in that request, starts no fetch after 12 s and stops at the host breaker. Slugs not reached stay in the site transient `jpk_git_update_recheck` (`at`, `due`); normal reads and cron fetch them under their usual limits, and the next click starts with them. A cached manifest is replaced, never deleted: a known update stays on offer when the host is down. A plugin whose loaded copy is older than 1.5 is not covered.
- Covered by `tests/test-updater-family.php`, identical in every JPKCom plugin (272 checks, red against 1.4.0; the three Git-worktree checks are red against 1.5.0, the sections marked 1.5.2 against 1.5.1; `UPDATER_OLD_FILE=<older updater>` also runs a real older copy beside it, in both load orders). Measured live on WordPress 7.1.3, single site and multisite.

### Plugin Updater Logging

The auto-updater (`includes/class-plugin-updater.php`) logs errors when `WP_DEBUG` is enabled:

```php
error_log( 'JPKCom Plugin Updater: ...' );
```

### Testing Language Switching

Check if locale switching is working:

```php
add_action( 'template_redirect', function() {
    if ( is_singular() ) {
        error_log( 'Current locale: ' . get_locale() );
        error_log( 'Post language: ' . get_post_meta( get_the_ID(), '_jpkcom_simplelang_language', true ) );
    }
}, 999 );
```

## Security Notes

Beyond the usual sanitise/escape/nonce/capability discipline, two things are specific to this plugin: a locale must be in `get_available_languages()` (plus `en_US`) before it can be stored or reach `switch_to_locale()`, and the auto-updater verifies the SHA256 checksum from the manifest before installing.

The settings sanitiser takes `mixed`, not `?array`. It used to be typed `?array`, which meant a non-array value from a hand-edited options form raised a `TypeError` *before* the `is_array()` guard inside could run — the guard was unreachable and the result was a fatal instead of the intended fallback.

## Coexistence with WPML

This plugin and WPML both hook the locale, and they are conceptually alternatives — a lightweight per-post override versus a full multilingual stack. Running both on one site has not been tested and is not a supported combination. During the 1.2.9 review both were briefly active on the `posts.ddev.site` instance; no concrete conflict was demonstrated, but note that WPML also filters `bloginfo`/`language`, so a bare `<html lang="de">` there may come from WPML rather than from this plugin.

## Tests

`tests/test-language.php` runs standalone — no WordPress. It stubs the functions the modules touch, requires the four includes, and calls their functions directly; the hreflang assertions capture output from the real emitter, so they read the markup a visitor would get. 36 cases across locale validation, BCP 47 conversion, hreflang and `x-default`, the `language_attributes` filter and the settings sanitiser. 13 of them fail against 1.2.8.

```bash
php tests/test-language.php            # exit 0 = green
php tests/test-translation-links.php
```

`tests/test-translation-links.php` runs against a small in-memory WordPress and works on behaviour: it renders the meta box, submits what a browser would submit for it, fires the registered `save_post` callback and compares the stored links of all posts. Covers the hreflang query (sticky posts, types excluded from search), merging, removing and healing sets, foreign posts, linked posts in other statuses, replaced and restored posts, the messages for refused posts, repeated saves of one form and the search mode. 163 cases, 102 of them red against 1.3.4. The rules were also run against random sets, rights and statuses: no link of a foreign post is lost, an unchanged save removes nothing, no refusal is silent, and after restoring every post the hreflang tags of all pages confirm each other. The script itself was tested with Chromium in the block editor and the classic editor, with and without JavaScript.

What the suites cannot cover is `switch_to_locale()` itself — whether a pack is installed, and the fact that it also returns `false` for a no-op switch. That needs a real instance; see the note in the Frontend Language section.

## Performance Considerations

- **Minimal overhead:** One meta query per post to check language
- **Native functions:** Uses WordPress `switch_to_locale()` (highly optimized)
- **No frontend assets:** No JavaScript or CSS loaded in frontend
- **Query optimization:** Only runs on singular pages
- **Early exit:** Checks post type activation before doing any work

## Troubleshooting

### Language not changing in frontend

1. Check if post type is enabled in Settings → Simple Lang
2. Verify language is selected in post meta box
3. Ensure language pack is installed (Settings → General)
4. Check for theme/plugin conflicts overriding locale
5. Enable WP_DEBUG and check debug.log

### Meta box not appearing

1. Verify post type is checked in Settings → Simple Lang
2. Check screen options (top right) - meta box might be hidden
3. Verify user has `edit_post` capability

### Oxygen conditions not working

1. Verify Oxygen Builder is installed and active
2. Check if conditions appear in Oxygen's condition dropdown
3. Ensure testing on singular post/page (conditions don't work on archives)

### Updates not appearing

1. Verify internet connection
2. Check GitHub Pages deployment status
3. Manually delete transient: `delete_transient( 'jpk_git_update_' . md5( 'jpkcom-simple-lang' ) )`

## API Documentation

PHPDoc output is regenerated on every release and published to [jpkcom.github.io/jpkcom-simple-lang/docs/](https://jpkcom.github.io/jpkcom-simple-lang/docs/).
