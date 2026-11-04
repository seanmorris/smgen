---
title: Open Graph
description-meta: Configure share banners, inherited Open Graph defaults, and page-specific link previews.
weight: 4.6
llms:
  section: guides
  description: Configure share banners, inherited Open Graph defaults, and page-specific link previews.
---

# Open Graph

<!-- <what keywords="open graph, og tags, social sharing, link preview, share banner"> -->
SMGen's default templates generate Open Graph `<meta property="…">` tags in
the document head. Titles, descriptions, and public URLs come from existing
page metadata. A site-wide banner supplies a default image that sections and
pages can replace.

Open Graph controls metadata available to link previews. JSON-LD remains a
separate description of the page's entities. See the
[Open Graph protocol](https://ogp.me/) for properties and object types.
<!-- </what> -->

## Set a Site Banner

<!-- <how keywords="site banner, default og image, OPENGRAPH, social image"> -->
Place an image in `static/images/share-banner.jpg` and configure `.smgen.yaml`:

```yaml
opengraph:
  og:image:
    url: /images/share-banner.jpg
    alt: Example project logo on a blue background
  og:locale: en_US
```

For a production build, set the public site root:

```bash
BASE_URL=https://example.com/project smgen build
```

The image URL becomes `https://example.com/project/images/share-banner.jpg`.
Local OG paths, including paths beginning with `/`, are relative to the site
root configured by `baseUrl`, following SMGen's asset convention.

For local raster images available in staged output, SMGen fills missing
`og:image:width`, `og:image:height`, and `og:image:type`. Supplied values take
precedence. External URLs remain external, and SMGen does not download images
or check remote availability. Local inspection stays within staged output.
<!-- </how> -->

## Override a Section or Page

Use the same property structure under `opengraph` in a directory's `.fm.yaml`
or a page's frontmatter:

```yaml
opengraph:
  og:type: article
  og:image:
    url: /images/release.jpg
    alt: The new release interface
  article:tag: [release, documentation]
```

An image override replaces the inherited image and all its associated
metadata. A different image never retains the site banner's dimensions, MIME
type, or alt text. Lists also replace inherited lists rather than appending.

Property precedence, from lowest to highest, is:

1. Built-in `og:type: website` and `og:site_name` from `productName`.
2. Site `opengraph` configuration.
3. Directory `opengraph` defaults, from `PAGES_DIR/.fm.yaml` to the page's directory.
4. Available ordinary page metadata and the generated page URL.
5. Explicit page `opengraph` properties.

Ordinary page metadata supplies these values:

| OG property | Source |
| --- | --- |
| `og:title` | First nonempty scalar `pagetitle`, then `title` |
| `og:description` | First nonempty scalar `description-meta`, then `description` |
| `og:url` | `canonical`, otherwise the generated public route with an absolute `baseUrl` |

This lets each page retain its own title and summary even when a site supplies
fallbacks. Directory titles are navigation labels and do not become page
titles. Set `og:type: article` explicitly for articles; dates, JSON-LD, and
`llms` fields do not implicitly generate OG properties. Text values are plain
text, not rendered Markdown.

Environment-specific site YAML replaces the complete `opengraph` setting,
consistent with other structured site settings. Directory and page overrides
then apply to that resolved site configuration.

The `OPENGRAPH` environment variable accepts a JSON object or boolean, such as
`OPENGRAPH='{"og:image":"/images/share-banner.jpg"}'` or `OPENGRAPH=false`.
Uppercase YAML `OPENGRAPH` remains a compatibility alias for `opengraph`.

## Disable or Remove Metadata

Set `opengraph: false` in site configuration, or `opengraph: false` in a
directory or page, to disable output at that scope. A more specific `true` or
mapping enables it again while retaining inherited property defaults.

```yaml
opengraph:
  og:image: null
  og:description: null
  article:tag: []
```

`null` removes a property, including any inferred value when used in page OG
overrides. Clearing a media root removes its entire group. An empty list
removes all values for a repeated property. A structured image field set to
`null`, such as `width`, also suppresses automatic detection for that field.

## Structured and Repeated Properties

Any qualified property name can contain a string, number, boolean, or a list
of those values. Each list entry emits another tag in authored order:

```yaml
opengraph:
  article:tag: [release, documentation]
  og:locale:alternate: [fr_FR, de_DE]
```

Media roots accept a URL string, one record, or an ordered list of strings
and records. Each record requires `url`:

```yaml
opengraph:
  og:image:
    - url: /images/overview.jpg
      alt: Overview of the application
      width: 1200
      height: 630
    - url: https://cdn.example.com/detail.png
      alt: Detail of the editing interface
  og:video:
    url: /media/demo.mp4
    type: video/mp4
    width: 1280
    height: 720
```

Image and video records accept `url`, `secure_url`, `type`, `width`, `height`,
and `alt`. Audio records accept `url`, `secure_url`, and `type`. Dimensions
must be positive integers. SMGen emits each media root immediately followed
by its structured properties, preserving the order of media items.

Flat properties such as `og:image:alt` are supported when there is exactly
one corresponding media item. They may amend an inherited single image.
`og:image:url` is an alias for `og:image`; the same alias applies to video and
audio. Do not specify both aliases in one scope. Use records for multiple
images so each image's metadata is unambiguous.

## URLs and Validation

Explicit absolute HTTP(S) URLs are preserved. Site-relative paths are encoded
without double-encoding existing escapes. Derived page URLs use SMGen's
public routes, including `/` for `index.html` and `/guides/` for
`guides/index.html`. A protocol-relative URL such as `//cdn.example.com/a.png`
uses the scheme of an absolute `baseUrl`.

An empty or relative `baseUrl` cannot resolve local URLs. SMGen quietly omits
those properties and their dependent media metadata while emitting other
usable tags. Missing titles, descriptions, or images do not cause warnings or
build failures. A complete OG object requires title, type, image, and URL;
partial output is useful during local development but does not supply the
complete object.

Malformed explicit data fails the build and identifies the source file and
property. Examples include unqualified names, unsupported media fields,
invalid dimensions, ambiguous flat media metadata, unsafe local paths, and
unsupported URL schemes. SMGen validates known URL properties and media,
but does not validate every extension vocabulary or verify remote resources.
The previous generated site remains intact after validation fails.

After deployment, inspect the page source and check a public URL using a
platform's sharing debugger, such as the
[Facebook Sharing Debugger](https://developers.facebook.com/tools/debug/).
The receiving platform determines the final preview and may cache it.

## Custom and Existing Templates

New default templates include OG rendering. Existing projects own their
template copies and must add the renderer inside `<head>`:

```php
<?php renderOpenGraph($frontmatter, $pageFile); ?>
```

Reusable `.smgen.php` template providers use:

```php
<?=$page->renderOpenGraph()?>
```

Remove manually authored tags replaced by the renderer to avoid duplicate
properties. Keep the JSON-LD renderer when the page also supplies `jsonld`.
OG values receive HTML attribute escaping and protection from Pandoc's
template syntax, so text such as `$title$` remains literal.
