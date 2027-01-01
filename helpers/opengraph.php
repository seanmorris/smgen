<?php

require_once(__DIR__ . '/getConf.php');
require_once(__DIR__ . '/frontmatter.php');

/** Report the authored property and source responsible for invalid metadata. */
function openGraphError($field, $source, $message)
{
	throw new \RuntimeException('Open Graph ' . $field . ' ' . $message . ' in ' . $source . '.');
}

/** Convert supported scalar values without losing boolean or zero values. */
function openGraphText($value, $field, $source)
{
	if(!is_scalar($value) || (is_float($value) && !is_finite($value)))
	{
		openGraphError($field, $source, 'must contain finite scalar values');
	}
	$text = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
	if(preg_match('//u', $text) !== 1 || str_contains($text, "\0"))
	{
		openGraphError($field, $source, 'must contain valid UTF-8 without NUL bytes');
	}
	return $text;
}

/** Identify an absolute HTTP URL without imposing ASCII-only host names. */
function openGraphAbsoluteUrl($url)
{
	$parts = parse_url($url);
	return is_array($parts) && isset($parts['host']) && $parts['host'] !== ''
		&& in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
		&& !preg_match('/[\x00-\x20\x7f\\\\]/', $url);
}

/** Validate and encode a site-relative path while preserving its URL suffix. */
function openGraphLocalUrl($url, $field, $source)
{
	$length = strcspn($url, '?#');
	$path = substr($url, 0, $length);
	$suffix = substr($url, $length);
	$segments = explode('/', ltrim($path, '/'));
	foreach($segments as &$segment)
	{
		$segment = rawurldecode($segment);
		if($segment === '.' || $segment === '..' || preg_match('~[\x00-\x1f\x7f/\\\\]~', $segment))
		{
			openGraphError($field, $source, 'contains an invalid local URL path');
		}
		$segment = rawurlencode($segment);
	}
	unset($segment);
	return '/' . implode('/', $segments) . $suffix;
}

/** Resolve public URLs, omitting local references when no absolute base exists. */
function openGraphUrl($value, $baseUrl, $field, $source)
{
	if(!is_string($value) || trim($value) === '' || preg_match('/[\x00-\x1f\x7f]/', $value))
	{
		openGraphError($field, $source, 'must be a nonempty HTTP(S) URL or site-relative path');
	}
	$url = trim(openGraphText($value, $field, $source));
	if(preg_match('/^[a-z][a-z0-9+.-]*:/i', $url))
	{
		if(!openGraphAbsoluteUrl($url)) openGraphError($field, $source, 'requires a valid HTTP(S) URL');
		return $url;
	}
	$hasBase = openGraphAbsoluteUrl($baseUrl)
		&& !isset(parse_url($baseUrl)['query']) && !isset(parse_url($baseUrl)['fragment']);
	if(str_starts_with($url, '//'))
	{
		if(!openGraphAbsoluteUrl('https:' . $url)) openGraphError($field, $source, 'requires a valid HTTP(S) URL');
		return $hasBase ? parse_url($baseUrl, PHP_URL_SCHEME) . ':' . $url : null;
	}
	$path = openGraphLocalUrl($url, $field, $source);
	return $hasBase ? rtrim($baseUrl, '/') . $path : null;
}

/** List properties whose scalar values are URLs in the standard vocabulary. */
function openGraphUrlProperty($property)
{
	return in_array($property, [
		'og:url', 'article:author', 'book:author', 'music:album', 'music:song',
		'music:musician', 'music:creator', 'video:actor', 'video:director',
		'video:writer', 'video:series',
	], true);
}

/** Describe the supported structured fields for a media property. */
function openGraphMediaFields($root)
{
	return $root === 'og:audio'
		? ['url', 'secure_url', 'type']
		: ['url', 'secure_url', 'type', 'width', 'height', 'alt'];
}

/** Validate a structured field while retaining null as an explicit suppression. */
function openGraphMediaField($value, $root, $name, $source)
{
	$field = $root . ':' . $name;
	if(!in_array($name, openGraphMediaFields($root), true)) openGraphError($field, $source, 'is not a supported media field');
	if($value === null) return null;
	if($name === 'url' || $name === 'secure_url')
	{
		openGraphUrl($value, '', $field, $source);
		return trim($value);
	}
	if($name === 'width' || $name === 'height')
	{
		if((!is_int($value) && !(is_string($value) && ctype_digit($value))) || (float) $value <= 0 || (float) $value > PHP_INT_MAX)
		{
			openGraphError($field, $source, 'must be a positive integer');
		}
		return (string) $value;
	}
	return openGraphText($value, $field, $source);
}

/** Normalize URL shorthand and structured media lists into independent records. */
function openGraphMedia($value, $root, $source)
{
	if($value === null) return null;
	$items = is_array($value) && array_is_list($value) ? $value : [$value];
	$records = [];
	foreach($items as $index => $item)
	{
		$context = $source . ' (' . $root . ' item ' . ($index + 1) . ')';
		if(is_string($item)) $item = ['url' => $item];
		if(!is_array($item) || array_is_list($item) || !isset($item['url']))
		{
			openGraphError($root, $context, 'requires a URL or a mapping containing url');
		}
		$record = [];
		foreach($item as $name => $fieldValue)
		{
			$record[$name] = openGraphMediaField($fieldValue, $root, $name, $context);
		}
		$records[] = $record;
	}
	return $records;
}

/** Apply one metadata scope, replacing lists and media roots atomically. */
function openGraphApplyLayer(&$properties, &$enabled, $layer, $source)
{
	if(is_bool($layer))
	{
		$enabled = $layer;
		return;
	}
	if(!is_array($layer) || ($layer !== [] && array_is_list($layer)))
	{
		openGraphError('opengraph', $source, 'must be a mapping, true, or false');
	}
	$enabled = true;
	$media = [];
	foreach($layer as $property => $value)
	{
		if(!is_string($property) || !preg_match('/^[A-Za-z][A-Za-z0-9_.-]*(?::[A-Za-z0-9_.-]+)+$/D', $property))
		{
			openGraphError((string) $property, $source, 'must be a qualified property name such as og:title');
		}
		if(preg_match('/^(og:(?:image|video|audio))(?::(.+))?$/D', $property, $match))
		{
			$root = $match[1];
			$name = $match[2] ?? 'url';
			if(array_key_exists($name, $media[$root] ?? [])) openGraphError($property, $source, 'duplicates a media field');
			$media[$root][$name] = $name === 'url'
				? openGraphMedia($value, $root, $source)
				: openGraphMediaField($value, $root, $name, $source);
			continue;
		}
		if($value !== null)
		{
			$values = is_array($value) ? $value : [$value];
			if(!array_is_list($values)) openGraphError($property, $source, 'must be a scalar or list of scalars');
			$value = [];
			foreach($values as $entry)
			{
				if(openGraphUrlProperty($property)) openGraphUrl($entry, '', $property, $source);
				$value[] = openGraphText($entry, $property, $source);
			}
		}
		$properties[$property] = ['value' => $value, 'source' => $source];
	}
	foreach($media as $root => $patch)
	{
		$records = array_key_exists('url', $patch) ? $patch['url'] : ($properties[$root]['value'] ?? null);
		unset($patch['url']);
		if($patch !== [])
		{
			if(!is_array($records) || count($records) !== 1)
			{
				openGraphError($root, $source, 'flat subproperties require exactly one media item; use structured records for multiple items');
			}
			$records[0] = array_replace($records[0], $patch);
		}
		$properties[$root] = ['value' => $records, 'source' => $source];
	}
}

/** Find directory defaults along the source's ancestry within PAGES_DIR. */
function openGraphDirectoryLayers($source, $pagesRoot)
{
	$root = realpath($pagesRoot);
	$directory = realpath(dirname($source));
	if($root === false || $directory === false || !is_file($source)
		|| ($directory !== $root && !str_starts_with($directory, $root . DIRECTORY_SEPARATOR)))
	{
		openGraphError('source', $source, 'must be a page inside PAGES_DIR');
	}
	// A symlinked source inherits from its published source directory, not its target.
	$relative = substr($directory, strlen($root));
	$directories = [$root];
	$current = $root;
	foreach(explode(DIRECTORY_SEPARATOR, trim($relative, DIRECTORY_SEPARATOR)) as $part)
	{
		if($part === '') continue;
		$current .= DIRECTORY_SEPARATOR . $part;
		$directories[] = $current;
	}
	$layers = [];
	foreach($directories as $directory)
	{
		$path = $directory . DIRECTORY_SEPARATOR . '.fm.yaml';
		$metadata = parseDirectoryFrontmatter($path);
		if(array_key_exists('opengraph', $metadata)) $layers[] = ['value' => $metadata['opengraph'], 'source' => $path];
	}
	return $layers;
}

/** Read dimensions only from contained, available raster assets in staged output. */
function openGraphImageDetails($url, $stagingRoot)
{
	if($stagingRoot === '' || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $url)) return [];
	$root = realpath($stagingRoot);
	$path = rawurldecode(substr($url, 0, strcspn($url, '?#')));
	$file = $root === false ? false : realpath($root . DIRECTORY_SEPARATOR . ltrim($path, '/'));
	if($file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file)) return [];
	$size = @getimagesize($file);
	if($size === false) return [];
	return ['width' => (string) $size[0], 'height' => (string) $size[1], 'type' => $size['mime']];
}

/** Encode a meta element for the PHP-to-Pandoc template pipeline. */
function openGraphTag($property, $content)
{
	if($content === null || ($content === '' && $property !== 'og:determiner')) return '';
	$escape = static fn($text) => str_replace('$', '$$', htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
	return "\t<meta property=\"" . $escape($property) . '" content="' . $escape($content) . "\" />\n";
}

/** Resolve site, directory, and page metadata into safely serialized OG tags. */
function openGraphDocument($frontmatter, $source, $context = [])
{
	$configuration = getConf('OPENGRAPH', $configurationSource);
	$context += [
		'configuration' => $configuration,
		'baseUrl' => (string) (getConf('BASE_URL') ?? ''),
		'productName' => getConf('PRODUCT_NAME') ?? '',
		'pagesRoot' => (string) (getConf('PAGES_DIR') ?? './pages'),
		'currentPage' => getenv('CURRENT_PAGE') ?: '',
		'stagingRoot' => getenv('SMGEN_BUILD_DIR') ?: '',
	];
	$enabled = true;
	$properties = [];
	$defaults = ['og:type' => 'website'];
	if(is_scalar($context['productName']) && (string) $context['productName'] !== '') $defaults['og:site_name'] = $context['productName'];
	openGraphApplyLayer($properties, $enabled, $defaults, 'built-in configuration');
	openGraphApplyLayer($properties, $enabled, $context['configuration'], $configurationSource);
	foreach(openGraphDirectoryLayers($source, $context['pagesRoot']) as $layer)
	{
		openGraphApplyLayer($properties, $enabled, $layer['value'], $layer['source']);
	}
	$hasPageLayer = array_key_exists('opengraph', $frontmatter);
	if(($hasPageLayer && $frontmatter['opengraph'] === false) || (!$hasPageLayer && !$enabled)) return '';
	$inferred = [];
	foreach(['og:title' => ['pagetitle', 'title'], 'og:description' => ['description-meta', 'description'], 'og:url' => ['canonical']] as $property => $fields)
	{
		foreach($fields as $field)
		{
			if(isset($frontmatter[$field]) && is_scalar($frontmatter[$field]) && trim((string) $frontmatter[$field]) !== '')
			{
				$inferred[$property] = $frontmatter[$field];
				break;
			}
		}
	}
	if(!isset($inferred['og:url']) && $context['currentPage'] !== '' && openGraphAbsoluteUrl($context['baseUrl']))
	{
		$inferred['og:url'] = implode('/', array_map('rawurlencode', explode('/', $context['currentPage'])));
	}
	openGraphApplyLayer($properties, $enabled, $inferred, $source);
	if($hasPageLayer) openGraphApplyLayer($properties, $enabled, $frontmatter['opengraph'], $source);
	if(!$enabled) return '';
	$html = '';
	foreach($properties as $property => $entry)
	{
		if($entry['value'] === null) continue;
		if(in_array($property, ['og:image', 'og:video', 'og:audio'], true))
		{
			foreach($entry['value'] as $record)
			{
				$url = openGraphUrl($record['url'], $context['baseUrl'], $property, $entry['source']);
				if($url === null) continue;
				$html .= openGraphTag($property, $url);
				if($property === 'og:image') $record += openGraphImageDetails($record['url'], $context['stagingRoot']);
				foreach(openGraphMediaFields($property) as $name)
				{
					if($name === 'url' || !isset($record[$name])) continue;
					$value = $name === 'secure_url'
						? openGraphUrl($record[$name], $context['baseUrl'], $property . ':' . $name, $entry['source'])
						: $record[$name];
					$html .= openGraphTag($property . ':' . $name, $value);
				}
			}
			continue;
		}
		foreach($entry['value'] as $value)
		{
			if(openGraphUrlProperty($property)) $value = openGraphUrl($value, $context['baseUrl'], $property, $entry['source']);
			$html .= openGraphTag($property, $value);
		}
	}
	return $html;
}

/** Emit Open Graph tags from a legacy PHP page template. */
function renderOpenGraph($frontmatter, $source)
{
	echo openGraphDocument($frontmatter, $source);
}
