<?php

/** Exercise Open Graph through real builds, including Pandoc and both engines. */
$root = dirname(__DIR__);
$site = $argv[1];

function ogExpect($condition, $message)
{
	if(!$condition) throw new RuntimeException($message);
}

function ogWrite($path, $contents)
{
	global $site;
	$target = $site . '/' . $path;
	if(!is_dir(dirname($target))) mkdir(dirname($target), 0755, true);
	file_put_contents($target, $contents);
}

function ogPage($path, $metadata)
{
	ogWrite('pages/' . $path, "---\n" . $metadata . "\n---\n\n# Test page\n");
}

function ogBuild($environment = [], $error = null)
{
	global $root, $site;
	$log = tempnam($site, 'build-log.');
	$process = proc_open([$root . '/smgen.sh', 'build'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'w'], 2 => ['redirect', 1]], $pipes, $site,
		array_replace(getenv(), ['BASE_URL' => 'https://example.test/project', 'SMGEN_ENGINE' => 'php', 'SMGEN_ENVIRONMENT' => '', 'environment' => ''], $environment));
	$status = proc_close($process);
	$output = file_get_contents($log);
	unlink($log);
	if($error === null)
	{
		ogExpect($status === 0, "Build failed:\n" . $output);
		ogExpect(!str_contains($output, 'Warning:') && !str_contains($output, 'Open Graph'), 'Successful builds must not warn about incomplete OG: ' . $output);
	}
	else
	{
		foreach((array) $error as $expected) ogExpect($status !== 0 && str_contains($output, $expected), 'Expected error ' . $expected . ': ' . $output);
	}
}

function ogTags($page)
{
	global $site;
	$html = file_get_contents($site . '/docs/' . $page);
	$end = strpos($html, '</head>');
	preg_match_all('~<meta property="([^"]+)" content="([^"]*)" />~', $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
	$tags = [];
	foreach($matches as $match)
	{
		ogExpect($match[0][1] < $end, 'OG tag must be in the head: ' . $page);
		$tags[] = [$match[1][0], html_entity_decode($match[2][0], ENT_QUOTES | ENT_HTML5, 'UTF-8')];
	}
	return $tags;
}

function ogValues($page, $property)
{
	return array_values(array_map(static fn($tag) => $tag[1], array_filter(ogTags($page), static fn($tag) => $tag[0] === $property)));
}

function ogCheck($page, $property, $expected)
{
	$actual = ogValues($page, $property);
	ogExpect($actual === $expected, $page . ' ' . $property . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual));
}

$configuration = <<<'YAML'
PRODUCT_NAME: Site name
OPENGRAPH:
  og:title: Site fallback title
  og:description: Site fallback description
  og:locale: en_US
  og:image:
    url: /banner.png
    alt: Site banner
    width: 1200
    height: 630
    type: image/custom
  article:tag: [default]
YAML;
ogWrite('.smgen.yaml', $configuration);
ogWrite('pages/.fm.yaml', "opengraph:\n  og:locale: en_GB\n");
$pixel = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
foreach(['banner.png', 'section.png', 'local & café.png'] as $asset) ogWrite('static/' . $asset, $pixel);
ogWrite('outside.png', $pixel);
symlink($site . '/outside.png', $site . '/static/outside.png');
ogPage('index.md', "title: Home\npagetitle: Home preview\ndescription-meta: Home description");
ogPage('override.md', <<<'YAML'
title: Ordinary title
description: Ordinary description
canonical: https://canonical.example/item?x=1&y=2
opengraph:
  og:title: 'Café & "quotes" <$title$> costs $10 </script><script>alert("og")</script>'
  og:url: https://override.example/item?x=1&y=2
  og:site_name: null
  og:image:
    url: https://cdn.example/override.png
    alt: Different artwork
  article:tag: [release, guide]
  example:zero: 0
  example:boolean: false
  example:decimal: 1.5
  og:determiner: ''
YAML);
ogPage('local.md', <<<'YAML'
title: Local image
opengraph:
  og:image:
    url: /local & café.png
    alt: Local artwork
YAML);
ogPage('multiple.md', <<<'YAML'
title: Multiple media
opengraph:
  og:type: article
  og:image:
    - url: https://cdn.example/first.png
      width: 640
      height: 320
      alt: First image
    - url: /local%20%26%20caf%C3%A9.png
      width: 800
      alt: Second image
  og:audio: /audio.mp3
  og:audio:type: audio/mpeg
  og:video:
    url: /video.mp4
    secure_url: https://cdn.example/video.mp4
    type: video/mp4
    width: 1280
    height: 720
  og:locale:alternate: [fr_FR, de_DE]
YAML);
ogPage('flat.md', <<<'YAML'
title: Flat image
opengraph:
  og:image:alt: Flat image description
  og:image:url: /local & café.png
  og:image:width: 75
  og:image:height: null
  og:image:type: null
YAML);
ogPage('clear.md', "title: Clear image\ndescription-meta: Page description\nopengraph:\n  og:image: null\n  og:description: null\n  article:tag: []");
ogPage('disabled.md', "title: Disabled\nopengraph: false");
ogPage('canonical.md', 'title: Canonical' . "\ncanonical: https://canonical.example/article?x=1&y=2");
ogPage('outside.md', "title: Outside image\nopengraph:\n  og:image: /outside.png");
ogPage('space %20 café #?.md', 'title: Encoded route');
ogWrite('linked-source.md', "---\ntitle: Linked source\n---\n\n# Linked source\n");
symlink($site . '/linked-source.md', $site . '/pages/linked.md');
ogWrite('pages/section/.fm.yaml', "opengraph:\n  og:type: article\n  og:locale: fr_FR\n  og:image:\n    url: /section.png\n    alt: Section artwork\n");
ogPage('section/index.md', 'title: Section');
ogWrite('pages/section/private/.fm.yaml', "opengraph: false\n");
ogPage('section/private/disabled.md', 'title: Private');
ogPage('section/private/enabled.md', "title: Enabled\nopengraph: true");
ogPage('section/private/custom.md', "title: Custom\nopengraph:\n  og:locale: de_DE");

ogBuild();
ogCheck('index.html', 'og:title', ['Home preview']);
ogCheck('index.html', 'og:description', ['Home description']);
ogCheck('index.html', 'og:type', ['website']);
ogCheck('index.html', 'og:site_name', ['Site name']);
ogCheck('index.html', 'og:url', ['https://example.test/project/']);
ogCheck('index.html', 'og:locale', ['en_GB']);
ogCheck('index.html', 'og:image', ['https://example.test/project/banner.png']);
ogCheck('index.html', 'og:image:width', ['1200']);
ogCheck('index.html', 'og:image:type', ['image/custom']);
ogCheck('override.html', 'og:title', ['Café & "quotes" <$title$> costs $10 </script><script>alert("og")</script>']);
ogExpect(!str_contains(file_get_contents($site . '/docs/override.html'), '<script>alert("og")</script>'), 'Unescaped metadata injected markup');
ogCheck('override.html', 'og:url', ['https://override.example/item?x=1&y=2']);
ogCheck('override.html', 'og:description', ['Ordinary description']);
ogCheck('override.html', 'og:site_name', []);
ogCheck('override.html', 'og:image:width', []);
ogCheck('override.html', 'og:image:height', []);
ogCheck('override.html', 'og:image:type', []);
ogCheck('override.html', 'og:image:alt', ['Different artwork']);
ogCheck('override.html', 'article:tag', ['release', 'guide']);
ogCheck('override.html', 'example:zero', ['0']);
ogCheck('override.html', 'example:boolean', ['false']);
ogCheck('override.html', 'example:decimal', ['1.5']);
ogCheck('override.html', 'og:determiner', ['']);
ogCheck('local.html', 'og:image', ['https://example.test/project/local%20%26%20caf%C3%A9.png']);
ogCheck('local.html', 'og:image:width', ['1']);
ogCheck('local.html', 'og:image:height', ['1']);
ogCheck('local.html', 'og:image:type', ['image/png']);
ogCheck('flat.html', 'og:image:width', ['75']);
ogCheck('flat.html', 'og:image:height', []);
ogCheck('flat.html', 'og:image:type', []);
ogCheck('flat.html', 'og:image:alt', ['Flat image description']);
ogCheck('multiple.html', 'og:audio', ['https://example.test/project/audio.mp3']);
ogCheck('multiple.html', 'og:audio:type', ['audio/mpeg']);
ogCheck('multiple.html', 'og:video:width', ['1280']);
ogCheck('multiple.html', 'og:video:secure_url', ['https://cdn.example/video.mp4']);
ogCheck('multiple.html', 'og:locale:alternate', ['fr_FR', 'de_DE']);
$imageTags = array_values(array_filter(ogTags('multiple.html'), static fn($tag) => str_starts_with($tag[0], 'og:image')));
ogExpect($imageTags === [
	['og:image', 'https://cdn.example/first.png'], ['og:image:width', '640'], ['og:image:height', '320'], ['og:image:alt', 'First image'],
	['og:image', 'https://example.test/project/local%20%26%20caf%C3%A9.png'], ['og:image:type', 'image/png'], ['og:image:width', '800'], ['og:image:height', '1'], ['og:image:alt', 'Second image'],
], 'Image metadata must remain adjacent to its corresponding root');
ogCheck('clear.html', 'og:image', []);
ogCheck('clear.html', 'og:image:alt', []);
ogCheck('clear.html', 'og:description', []);
ogCheck('clear.html', 'article:tag', []);
ogExpect(ogTags('disabled.html') === [] && ogTags('section/private/disabled.html') === [], 'Disabled scopes emitted OG');
ogCheck('section/index.html', 'og:url', ['https://example.test/project/section/']);
ogCheck('section/index.html', 'og:image:width', ['1']);
ogCheck('section/private/enabled.html', 'og:image:alt', ['Section artwork']);
ogCheck('section/private/enabled.html', 'og:locale', ['fr_FR']);
ogCheck('section/private/custom.html', 'og:locale', ['de_DE']);
ogCheck('canonical.html', 'og:url', ['https://canonical.example/article?x=1&y=2']);
ogCheck('space %20 café #?.html', 'og:url', ['https://example.test/project/space%20%2520%20caf%C3%A9%20%23%3F.html']);
ogCheck('linked.html', 'og:url', ['https://example.test/project/linked.html']);
ogCheck('linked.html', 'og:locale', ['en_GB']);
ogCheck('outside.html', 'og:image:width', []);

$expected = [];
foreach(['index.html', 'override.html', 'multiple.html', 'local.html', 'flat.html', 'section/private/enabled.html', 'disabled.html'] as $page) $expected[$page] = ogTags($page);
ogBuild(['SMGEN_ENGINE' => 'bash']);
foreach($expected as $page => $tags) ogExpect(ogTags($page) === $tags, 'Bash/PHP OG mismatch: ' . $page);
foreach(['page', 'header', 'footer'] as $template) copy($root . '/templates/reusable/' . $template . '.smgen.php', $site . '/templates/' . $template . '.smgen.php');
file_put_contents($site . '/.smgen-rc', "\nHEADER=templates/header.smgen.php\nFOOTER=templates/footer.smgen.php\n", FILE_APPEND);
ogBuild();
foreach($expected as $page => $tags) ogExpect(ogTags($page) === $tags, 'Reusable/legacy OG mismatch: ' . $page);

foreach(['', '/project'] as $base)
{
	ogBuild(['BASE_URL' => $base]);
	ogCheck('index.html', 'og:url', []);
	ogCheck('index.html', 'og:image', []);
	ogCheck('index.html', 'og:image:width', []);
	ogCheck('index.html', 'og:title', ['Home preview']);
	ogCheck('override.html', 'og:image', ['https://cdn.example/override.png']);
	ogCheck('canonical.html', 'og:url', ['https://canonical.example/article?x=1&y=2']);
}

ogWrite('.smgen.production.yaml', "OPENGRAPH:\n  og:site_name: Production site\n  og:image: https://cdn.example/production.png\n");
ogBuild(['SMGEN_ENVIRONMENT' => 'production']);
ogCheck('index.html', 'og:site_name', ['Production site']);
ogCheck('index.html', 'og:image', ['https://cdn.example/production.png']);
ogCheck('index.html', 'og:image:alt', []);

// Disable the site without discarding defaults supplied by a re-enabled section.
ogWrite('.smgen.yaml', "OPENGRAPH: false\n");
ogWrite('pages/.fm.yaml', "{}\n");
ogBuild();
ogExpect(ogTags('index.html') === [], 'Site opt-out emitted OG');
ogCheck('section/index.html', 'og:image:alt', ['Section artwork']);
ogWrite('.smgen.yaml', $configuration);
ogBuild();
$previous = hash_file('sha256', $site . '/docs/index.html');
$badValues = [
	"opengraph: [invalid]" => 'must be a mapping',
	"opengraph: null" => 'must be a mapping',
	"opengraph:\n  title: invalid" => 'qualified property name',
	"opengraph:\n  og:title: {bad: nested}" => 'scalar or list',
	"opengraph:\n  og:image: {alt: missing-url}" => 'mapping containing url',
	"opengraph:\n  og:image: {url: /x.png, width: -1}" => 'positive integer',
	"opengraph:\n  og:image: {url: /x.png, surprise: 1}" => 'supported media field',
	"opengraph:\n  og:image: [https://example.test/one, https://example.test/two]\n  og:image:alt: ambiguous" => 'exactly one media item',
	"opengraph:\n  og:image: javascript:alert(1)" => 'HTTP(S) URL',
	"opengraph:\n  og:image: /%2e%2e/outside.png" => 'invalid local URL path',
	"opengraph:\n  og:image: file:///etc/passwd" => 'HTTP(S) URL',
];
foreach($badValues as $metadata => $message)
{
	ogPage('index.md', "title: Replacement\n" . $metadata);
	$sourceHash = hash_file('sha256', $site . '/pages/index.md');
	ogBuild([], [$message, 'pages/index.md']);
	ogExpect(hash_file('sha256', $site . '/docs/index.html') === $previous, 'Failed OG validation replaced output');
	ogExpect(hash_file('sha256', $site . '/pages/index.md') === $sourceHash, 'Validation modified authored metadata');
}
ogPage('index.md', 'title: Restored');
ogWrite('pages/section/.fm.yaml', "opengraph:\n  og:image: {url: /x.png, height: 0}\n");
ogBuild([], 'section/.fm.yaml');
ogWrite('pages/section/.fm.yaml', "{}\n");
ogWrite('.smgen.yaml', "OPENGRAPH: [invalid]\n");
ogBuild([], '.smgen.yaml');
ogWrite('.smgen.yaml', $configuration);
ogWrite('.smgen.production.yaml', "OPENGRAPH: [invalid]\n");
ogBuild(['SMGEN_ENVIRONMENT' => 'production'], '.smgen.production.yaml');
ogExpect(hash_file('sha256', $site . '/docs/index.html') === $previous, 'Invalid inherited metadata replaced output');
echo "PASS: Open Graph rendering, inheritance, URLs, escaping, and rollback\n";
