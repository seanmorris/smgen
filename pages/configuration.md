---
title: Configuration
description-meta: Configure paths, assets, search, menus, feeds, and build behavior.
weight: 3
llms:
  section: reference
  description: Configure paths, assets, search, menus, feeds, and build behavior.
---

# Configuration

SMGen reads project configuration from the current working directory. Run every
command from the project root unless you supply all required paths through the
calling environment.

## Precedence

<!-- <what keywords="configuration order, which value wins, project yaml override"> -->
<!-- <where keywords="local override, override project yaml, configuration source"> -->
SMGen resolves supported settings in this order, from lowest to highest:

1. built-in defaults
2. `.smgen.yaml`
3. `.smgen.<environment>.yaml`
4. `.smgen-rc`
5. `.env`
6. values exported by the calling process

Set `SMGEN_ENVIRONMENT=production` to load `.smgen.production.yaml`, or use
`smgenEnvironment: production` in YAML. The legacy `environment` alias is also
supported; in the shell, it selects the file when `SMGEN_ENVIRONMENT` is empty.
Environment names may contain letters, numbers, periods, underscores, and hyphens.

Use `.smgen.yaml` for fixed declarative values. Use `.smgen-rc` for shell
expansion or computed values. Use `.env` for local overrides. SMGen sources the
two shell files, so only use configuration from a trusted project.
<!-- </where> -->
<!-- </what> -->

## Setting Names and Value Types

Use lowercase and camelCase names in YAML and template lookups. Shell files
and environment variables use uppercase names with underscores:

| YAML / template name | Environment name |
| --- | --- |
| `opengraph` | `OPENGRAPH` |
| `baseUrl` | `BASE_URL` |
| `devPort` | `DEV_PORT` |
| `rssFeeds` | `RSS_FEEDS` |
| `smgenEnvironment` | `SMGEN_ENVIRONMENT` |

Existing uppercase YAML keys and template lookups remain supported. For
example, `getConf('baseUrl')` and `getConf('BASE_URL')` return the same value;
reusable templates can use `$page->config('baseUrl')`. Each configuration layer
is normalized before merging. Defining both `BASE_URL` and `baseUrl` in one
file is an error, even if their values match.

Normalization applies only to registered top-level settings. Custom setting
names, plugin options, `og:image`, `@type`, and other nested keys retain their
spelling. YAML mappings and lists retain their nested value types. A higher
layer replaces an entire setting, including a list or mapping; it does not
append entries or recursively merge objects. Open Graph's directory and page
property inheritance happens separately, after site configuration resolves.

Environment variables start as strings. SMGen decodes each registered setting
according to its type:

| Environment assignment | Resolved value |
| --- | --- |
| `DEV_PORT=8000` | Integer `8000` |
| `INHERIT_CORE_STATIC=true` | Boolean `true` |
| `SEARCH_ENABLED=auto` | String `auto`, or a boolean when explicitly enabled/disabled |
| `OPENGRAPH=false` | Boolean `false` |
| `TITLE_PREFIX=false` | Literal string `false` |
| `STYLES='["/a.css","/b.css"]'` | Ordered list of two paths |
| `OPENGRAPH='{"og:image":"/share.jpg"}'` | Mapping with one property |

String settings preserve their contents, including whitespace and literal
`false` or `null`. Numeric and boolean settings reject invalid values.
`devPort` is a nonnegative integer; `buildJobs` accepts a positive integer or
`auto`. `inheritCoreStatic` and `searchEnabled` accept `true`/`false`, `1`/`0`,
and `yes`/`no`; `searchEnabled` also accepts `auto`. Open Graph accepts a mapping or a JSON
boolean, so use `OPENGRAPH=false` to disable it.

List variables accept JSON arrays or the existing newline-separated format.
JSON arrays support structured plugin activations and preserve nested numbers,
booleans, lists, and nulls. Mapping variables (`MENUS`, `MENU_REGIONS`,
`RSS_FEEDS`, `LLMS`, `OPENGRAPH`) accept JSON objects. Invalid JSON or a wrong
top-level type stops the build and names the setting and its source.

An absent variable leaves lower layers in place. An empty string clears a
string setting, while an empty list, an empty list variable, or a null list
clears its entries. Nullable settings retain explicit nulls; for example,
`RSS_FEEDS=null` clears feeds and `LLMS=null` disables the index. Open Graph
requires `false` to disable its site setting; `OPENGRAPH=null` is invalid.
Both build engines and both template APIs receive the same resolved types.

## Site and Page Settings

The following scalar settings use these names in YAML and the corresponding
uppercase names in shell configuration or the calling environment:

- `baseUrl`: prefix for generated links and sitemap URLs. Default: empty.
- `productName`: site name shown by the default header. Default: empty.
- `tagline`: subtitle shown by the default header. Default: empty.
- `organization`: organization shown by the default footer. Default: empty.
- `titlePrefix`: prefix for HTML page titles. Default: empty.
- `defaultTheme`: class on the root `html` element. Default: `theme-default`.
- `highlightStyle`: Pandoc syntax highlight style. Default: `zenburn`.
- `header`: default header include. Default: `templates/header.php`.
- `footer`: default footer include. Default: `templates/footer.php`.
- `devPort`: port used by `serve` and `watch`. Default: `8000`.
- `smgenEngine`: build implementation, `php` or `bash`. Default: `php`.
- `buildJobs`: number of Pandoc processes that convert pages at the same time,
  or `auto` for one per CPU. Set `1` to convert pages one at a time. Default: `auto`.

SMGen removes a trailing slash from `baseUrl` when it joins URLs, so either
form is accepted.

## Project Paths

- `outputDir`: generated site directory. Default: `./docs`.
- `pagesDir`: Markdown and source page directory. Default: `./pages`.
- `templateDir`: page and include template directory. Default: `./templates`.
- `staticDir`: project static asset directory. Default: `./static`.
- `helpersDir`: project helper override directory. Default: `./helpers`.

All relative paths resolve from the current working directory. Project copies
of `domain.lua`, `navigation-data.php`, `llms.php`, `rss.php`, `sitemap.php`, and
`navbar.php` can override their documented core behavior through
`helpersDir`. Template selection and asset copying reject paths that escape
their configured roots.

## Styles and Scripts

These list settings accept YAML sequences, JSON arrays in shell variables,
or newline-separated shell values:

- `styles`: stylesheet URLs rendered as `link` elements.
- `inlineStyles`: local CSS files passed to Pandoc as inline header content.
- `scripts`: blocking script URLs in the document head.
- `deferScripts`: deferred script URLs in the document head.
- `inlineScripts`: local JavaScript files inlined in the document head.
- `bodyScripts`: script URLs inserted before the closing body tag.
- `inlineBodyScripts`: local JavaScript files inlined before the closing body tag.

YAML example:

```yaml
styles:
  - /default.css
  - /theme.css
deferScripts:
  - /main.js
bodyScripts:
  - /analytics.js
```

Shell example:

```bash
STYLES=$(cat <<-END
/default.css
/theme.css
END
)
```

SMGen resolves root-relative asset URLs against `baseUrl`. Absolute HTTP URLs,
protocol-relative URLs, data URLs, `mailto` links, and `tel` links pass through
unchanged.

## Core Assets

Project assets from `staticDir` always overlay the staged output.

Set `INHERIT_CORE_STATIC=1` to copy every built-in SMGen asset first. Leave it
at its default value of `0` when the project owns every published asset.

Use `coreAssets` to copy selected built-in files instead:

```yaml
coreAssets:
  - scrollbar.css
  - default.css
  - main.js
  - search.svg
```

`coreAssets` takes precedence over `inheritCoreStatic`. Each entry must stay
inside SMGen's built-in `static/` directory.

## Search

- `searchEnabled`: `auto`, `true`, or `false` (also `1` or `0`). Default: `auto`.
- `searchReader`: browser reader module URL. Default: `/vendor/smgen-search/SearchReader.mjs`.
- `smgSearch`: search index command. Default: `smgen-search`.

With `SEARCH_ENABLED=auto`, search is enabled when `smgSearch` is available or
`STATIC_DIR/search.bin` exists. With `SEARCH_ENABLED=1`, a build fails unless it
can run the indexer or copy a prebuilt index. With `SEARCH_ENABLED=0`, the
default header omits the search interface.

When the indexer is available, each build creates a new `search.bin` from
`pagesDir`. The default browser script waits for focus or a query before it
loads the reader and index.

## Navigation

One legacy setting remains supported:

- `navigationWidgets`: the `tree` widget for sites without `menuRegions`.
  Default: `tree`.

`plugins` is an ordered list of plugin manifest paths, local npm package names,
or structured activations. Structured entries can set `use`, `options`,
`pages`, and `watch`:

```yaml
plugins:
  - use: smgen-assistant
    options:
      config: .smgen-assistant.yaml
    pages:
      include: ['**/*']
```

Use YAML or a JSON array for structured entries. Shell configuration and
environment variables also accept newline-separated manifest paths and package names.

`menus` and `menuRegions` are structured mappings. Define them in YAML or set
`MENUS` and `MENU_REGIONS` to JSON objects in shell configuration. See
[Navigation and Plugins](navigation.html) for their schema and rendering API.
See [Build Plugins](plugins.html) for versioned manifests, page selectors,
assets, hooks, generated pages, and watch paths.

## Open Graph

Open Graph output is enabled by default in the standard templates. Set
`opengraph` in `.smgen.yaml` or an environment-specific YAML file to define
site-wide defaults:

```yaml
opengraph:
  og:image:
    url: /images/share-banner.png
    alt: Example project banner
  og:locale: en_US
```

Use `opengraph: false` to disable the site default. Sections and pages can
override it through `opengraph` metadata. Environment-specific files or an
`OPENGRAPH` JSON object replace the complete site setting, following normal
configuration precedence. See [Open Graph](opengraph.html)
for inheritance, property overrides, and template integration.

## RSS Feeds

`rssFeeds` is a mapping of named RSS 2.0 feeds. Define it in `.smgen.yaml` or
an environment-specific YAML file. Each definition requires `title` and
`description`. It may also set `path`, `link`, `language`, `limit`,
`namespaces`, and `channel`.

```yaml
rssFeeds:
  main:
    path: /rss.xml
    title: Example Site
    description: Recent articles
    link: /
    language: en-us
    limit: 20
```

See [RSS Feeds](rss.html) for feed definitions, page membership, dates, and
custom channel and item data.

## llms.txt

`llms` is a mapping that enables a curated Markdown index of selected HTML
pages. Define the index title, summary, optional details, and named sections in
`.smgen.yaml` or an environment-specific YAML file:

```yaml
llms:
  title: Example Documentation
  summary: Build and publish an Example site.
  sections:
    start:
      title: Start Here
      weight: 0
    reference:
      title: Reference
      weight: 20
```

The build writes `/llms.txt` only when `llms` is enabled. See
[llms.txt](llms.html) for page and directory selection, fallback fields, output
format, and template discovery.

## Executables and Proofreading

- `php`: PHP command. Default: `php`.
- `pandoc`: Pandoc command. Default: `pandoc`.
- `yq`: `yq` command used by the Bash fallback. Default: `yq`.
- `smgSearch`: search index command. Default: `smgen-search`.
- `aspell`: spell-check command. Default: `aspell`.
- `aspellDict`: personal dictionary path. Default: `aspell.txt`.

## Hooks

Place executable shell logic in either project hook:

- `before-smgen.sh`: runs before navigation compilation and page rendering.
- `after-smgen.sh`: runs after the staged output replaces the previous output.

SMGen runs hooks with Bash. A failed before hook stops the build before output
replacement. A failed after hook restores the previous output. Versioned
plugin hooks run against staged output and are described in
[Build Plugins](plugins.html).

## Output Ownership

A successful build replaces `outputDir` completely. Files left in an older
output disappear. Keep authored pages, templates, helpers, and assets in their
source directories.

SMGen refuses an output path that is a symbolic link, contains the project
root, or contains a configured source directory. It creates the replacement in
a temporary sibling directory so the final rename stays on the same
filesystem.
