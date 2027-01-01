<?php

/** Exercise canonical configuration and typed values across both build engines. */
require_once dirname(__DIR__) . '/src/autoload.php';

use Smgen\Config;

$root = dirname(__DIR__);
$site = $argv[1];
$unit = $site . '/config-fixture';
mkdir($unit);

function configExpect($actual, $expected, string $message): void
{
	if($actual !== $expected) throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}

function configError(callable $callback, array $fragments): void
{
	try
	{
		$callback();
	}
	catch(RuntimeException $error)
	{
		foreach($fragments as $fragment) configExpect(str_contains($error->getMessage(), $fragment), true, $error->getMessage());
		return;
	}
	throw new RuntimeException('Expected configuration error: ' . implode(', ', $fragments));
}

function configEnvironment(array $values, callable $callback): mixed
{
	$previous = [];
	foreach($values as $name => $value)
	{
		$previous[$name] = getenv($name);
		putenv($value === null ? $name : $name . '=' . $value);
	}
	try { return $callback(); }
	finally
	{
		foreach($previous as $name => $value) putenv($value === false ? $name : $name . '=' . $value);
	}
}

$clean = array_fill_keys(array_merge(array_keys(Config::DEFAULTS), ['environment', 'SMGEN_CONFIG_SNAPSHOT', 'SMGEN_CONFIG_OVERRIDES']), null);
configEnvironment($clean, function() use ($unit): void {
	$base = <<<'YAML'
BASE_URL: https://base.example
devPort: 8001
titlePrefix: null
inheritCoreStatic: false
styles: [/base.css, /second.css]
opengraph:
  og:image: /base.jpg
  og:locale: en_US
plugins:
  - use: sample
    options:
      ENV_VAR: false
      envVar: 0
      '@type': Thing
      list: [false, 0, 2.5, null, 'false']
CUSTOM_KEY:
  ENV_VAR: kept
YAML;
	file_put_contents($unit . '/.smgen.yaml', $base);
	file_put_contents($unit . '/.smgen.production.yaml', "baseUrl: https://production.example\nSTYLES: [/production.css]\nOPENGRAPH: {og:locale: fr_FR}\n");
	$config = Config::load($unit, false);
	foreach(array_keys(Config::DEFAULTS) as $legacy)
	{
		$canonical = Config::canonicalName($legacy);
		configExpect($config->get($canonical), $config->get($legacy), 'Legacy alias ' . $legacy);
		configExpect(array_key_exists($legacy, $config->all()), false, 'Canonical storage ' . $legacy);
	}
	configExpect($config->get('baseUrl'), 'https://base.example', 'BASE_URL normalization');
	configExpect($config->get('devPort'), 8001, 'YAML integer');
	configExpect($config->get('titlePrefix', 'fallback'), null, 'Explicit null differs from missing');
	configExpect($config->get('missing', 'fallback'), 'fallback', 'Missing setting default');
	configExpect($config->get('CUSTOM_KEY'), ['ENV_VAR' => 'kept'], 'Custom keys retain spelling');
	configExpect($config->get('customKey'), null, 'Unknown keys are not normalized');
	$options = $config->get('plugins')[0]['options'];
	configExpect($options, ['ENV_VAR' => false, 'envVar' => 0, '@type' => 'Thing', 'list' => [false, 0, 2.5, null, 'false']], 'Nested keys and values survive');
	configExpect($config->with('TITLE_PREFIX', 'changed')->get('titlePrefix'), 'changed', 'Runtime aliases');
	$production = Config::load($unit, false, 'production');
	configExpect($production->get('BASE_URL'), 'https://production.example', 'Cross-layer aliases');
	configExpect($production->get('styles'), ['/production.css'], 'Lists replace rather than append');
	configExpect($production->get('opengraph'), ['og:locale' => 'fr_FR'], 'Mappings replace rather than recursively merge');
	configExpect($production->source('opengraph'), realpath($unit . '/.smgen.production.yaml'), 'Source survives alias resolution');
	$values = [
		'DEV_PORT' => ['0', 0],
		'BUILD_JOBS' => ['3', 3],
		'INHERIT_CORE_STATIC' => ['true', true],
		'SEARCH_ENABLED' => ['false', false],
		'TITLE_PREFIX' => ['false', 'false'],
		'PRODUCT_NAME' => ['null', 'null'],
		'TAGLINE' => [" space \n", " space \n"],
		'ORGANIZATION' => ['', ''],
		'STYLES' => ['["/one.css","/two.css"]', ['/one.css', '/two.css']],
		'DEFER_SCRIPTS' => ["/one.js\n/two.js\n", ['/one.js', '/two.js']],
		'PLUGINS' => ['[{"use":"sample","options":{"ENV_VAR":false,"@type":"Thing","list":[0,null,2.5]}}]', [['use' => 'sample', 'options' => ['ENV_VAR' => false, '@type' => 'Thing', 'list' => [0, null, 2.5]]]]],
		'OPENGRAPH' => ['{"og:image":"/share.jpg","example:zero":0}', ['og:image' => '/share.jpg', 'example:zero' => 0]],
		'RSS_FEEDS' => ['null', null],
		'LLMS' => ['false', false],
		'MENUS' => ['{}', []],
	];
	foreach($values as $name => [$raw, $expected]) configExpect(Config::decodeEnvironment($name, $raw), $expected, 'Typed environment ' . $name);
	configExpect(Config::decodeEnvironment('OPENGRAPH', 'false'), false, 'Open Graph boolean');
	configExpect(Config::decodeEnvironment('SEARCH_ENABLED', ' YES '), true, 'Legacy boolean spellings');
	configExpect(Config::decodeEnvironment('DEV_PORT', '08000'), 8000, 'Decimal port with leading zero');
	configExpect(Config::decodeEnvironment('STYLES', ''), [], 'Empty list');
	configExpect(Config::decodeEnvironment('STYLES', 'null'), [], 'Null list clears entries');
	configEnvironment(array_map(static fn($entry) => $entry[0], $values), function() use ($unit, $values): void {
		$config = Config::load($unit);
		foreach($values as $name => [$raw, $expected]) configExpect($config->get($name), $expected, 'Loaded environment ' . $name);
	});
	configEnvironment($config->environment(), function() use ($unit, $config): void {
		configExpect(Config::load($unit)->all(), $config->all(), 'Shell snapshot preserves all types');
		require_once dirname(__DIR__) . '/helpers/getConf.php';
		$previousDirectory = getcwd();
		chdir($unit);
		try
		{
			configExpect(getConf('titlePrefix'), null, 'Legacy helper preserves null');
			configExpect(getConf('plugins'), $config->get('PLUGINS'), 'Legacy helper preserves nested types');
			getConf('opengraph', $source);
			configExpect($source, realpath($unit . '/.smgen.yaml'), 'Legacy helper preserves source');
			configEnvironment(['OPENGRAPH' => 'false'], static fn() => configExpect(getConf('opengraph'), false, 'Runtime overrides are not cached'));
		}
		finally { chdir($previousDirectory); }
	});
	file_put_contents($unit . '/.smgen.0.yaml', "productName: Zero environment\n");
	foreach(['SMGEN_ENVIRONMENT', 'environment'] as $name)
	{
		configEnvironment([$name => '0'], static fn() => configExpect(Config::load($unit)->get('productName'), 'Zero environment', 'Environment named zero'));
	}
	foreach([
		['STYLES', '{}', 'must be a list'], ['STYLES', '[bad', 'Invalid JSON'],
		['OPENGRAPH', '[]', 'must be a mapping'], ['OPENGRAPH', 'null', 'must be a mapping'],
		['OPENGRAPH', '"false"', 'must be a mapping'], ['LLMS', 'true', 'must be a mapping'],
		['RSS_FEEDS', 'false', 'must be a mapping'], ['MENUS', 'plain text', 'Invalid JSON'],
		['DEV_PORT', '3.5', 'must be a nonnegative integer'], ['DEV_PORT', 'null', 'must be a nonnegative integer'],
		['SEARCH_ENABLED', '', 'must be auto'], ['BUILD_JOBS', '0', 'positive integer'],
	] as [$name, $value, $error]) configError(static fn() => Config::decodeEnvironment($name, $value), [$error, 'environment variable ' . $name]);
	foreach(["BASE_URL: first\nbaseUrl: second", "opengraph: false\nOPENGRAPH: true", "environment: first\nsmgenEnvironment: second"] as $yaml)
	{
		file_put_contents($unit . '/.smgen.yaml', $yaml);
		configError(static fn() => Config::load($unit, false), ['Duplicate configuration aliases', '.smgen.yaml']);
	}
	file_put_contents($unit . '/.smgen.yaml', $base);
	file_put_contents($unit . '/.smgen.production.yaml', "styles: []\nSTYLES: []\n");
	configError(static fn() => Config::load($unit, false, 'production'), ['Duplicate configuration aliases', '.smgen.production.yaml']);
});

// Real builds exercise shell-file precedence, JSON values, and both template APIs.
file_put_contents($site . '/.smgen.yaml', <<<'YAML'
baseUrl: https://base.example
productName: Base
organization: Base organization
tagline: false
titlePrefix: null
devPort: 8001
inheritCoreStatic: false
searchEnabled: false
styles: [/base.css]
opengraph: {og:image: /base.jpg, og:locale: en_US}
YAML);
file_put_contents($site . '/.smgen.production.yaml', "PRODUCT_NAME: Production\nBASE_URL: https://production.example\nTAGLINE: Production tagline\nINHERIT_CORE_STATIC: true\nstyles: [/production.css]\n");
file_put_contents($site . '/.smgen-rc', "TITLE_PREFIX=rc\nTAGLINE=0\nSTYLES='[\"/rc.css\"]'\n");
file_put_contents($site . '/.env', <<<'BASH'
SMGEN_ENVIRONMENT=production
TITLE_PREFIX=env
INHERIT_CORE_STATIC=0
STYLES='["/env.css"]'
OPENGRAPH='{"og:title":"Environment title"}'
MENUS='{"primary":{"renderer":"flat","showLabel":false,"links":[{"id":"home","page":"index.md"}]}}'
MENU_REGIONS='{"header":["primary"]}'
RSS_FEEDS=null
LLMS=false
BASH);
file_put_contents($site . '/plugin.yaml', "id: config-test\nmenus: {}\n");
file_put_contents($site . '/templates/probe.php', <<<'PHP'
<?php
require_once getenv('SMGEN_CORE_DIR') . '/helpers/bootstrap.php';
$report = [];
foreach(['BASE_URL', 'PRODUCT_NAME', 'TITLE_PREFIX', 'ORGANIZATION', 'TAGLINE', 'DEV_PORT', 'INHERIT_CORE_STATIC', 'SEARCH_ENABLED', 'STYLES', 'MENUS', 'MENU_REGIONS', 'RSS_FEEDS', 'LLMS', 'OPENGRAPH'] as $name) {
  $canonical = Smgen\Config::canonicalName($name);
  if(getConf($name) !== getConf($canonical)) throw new RuntimeException('Mismatched alias: ' . $name);
  $report[$canonical] = getConf($canonical);
}
?><!DOCTYPE html><html><head><?php renderOpenGraph($frontmatter, $pageFile); ?></head><body><pre id="configuration"><?php echo htmlspecialchars(json_encode($report, JSON_THROW_ON_ERROR), ENT_QUOTES); ?></pre>$body$</body></html>
PHP);
file_put_contents($site . '/templates/probe.smgen.php', <<<'PHP'
<?php
return static function(Smgen\Template\PageContext $page): string {
  $report = [];
  foreach(['BASE_URL', 'PRODUCT_NAME', 'TITLE_PREFIX', 'ORGANIZATION', 'TAGLINE', 'DEV_PORT', 'INHERIT_CORE_STATIC', 'SEARCH_ENABLED', 'STYLES', 'MENUS', 'MENU_REGIONS', 'RSS_FEEDS', 'LLMS', 'OPENGRAPH'] as $name) {
    $canonical = Smgen\Config::canonicalName($name);
    if($page->config($name) !== $page->config($canonical) || getConf($canonical) !== $page->config($canonical)) throw new RuntimeException('Mismatched alias: ' . $name);
    $report[$canonical] = $page->config($canonical);
  }
  return '<!DOCTYPE html><html><head>' . $page->renderOpenGraph() . '</head><body><pre id="configuration">' . $page->escape(json_encode($report, JSON_THROW_ON_ERROR)) . '</pre>$body$</body></html>';
};
PHP);

function configBuild(string $engine, string $template, array $overrides = [], ?string $error = null): ?array
{
	global $root, $site, $clean;
	file_put_contents($site . '/pages/index.md', "---\ntitle: Home\ntemplate: templates/$template\n---\n\n# Home\n");
	$environment = array_diff_key(getenv(), $clean);
	$environment = array_replace($environment, ['SMGEN_ENGINE' => $engine, 'DEV_PORT' => '0', 'ORGANIZATION' => '', 'TITLE_PREFIX' => 'false', 'STYLES' => '["/caller.css","/second.css"]', 'PLUGINS' => '[{"use":"./plugin.yaml","options":{"ENV_VAR":false,"envVar":0}}]', 'OPENGRAPH' => '{"og:title":"Caller title","og:locale":"fr_FR"}'], $overrides);
	$log = $site . '/configuration-build.log';
	$command = ['env'];
	foreach($environment as $name => $value) if($value === '') $command[] = $name . '=';
	$command = array_merge($command, [$root . '/smgen.sh', 'build']);
	$process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'w'], 2 => ['redirect', 1]], $pipes, $site, $environment);
	$status = proc_close($process);
	$output = file_get_contents($log);
	if($error !== null)
	{
		configExpect($status !== 0 && str_contains($output, $error), true, 'Expected build error: ' . $error . "\n" . $output);
		return null;
	}
	configExpect($status, 0, 'Configuration build failed: ' . $output);
	configExpect(str_contains($output, 'Warning:'), false, 'Configuration build warnings');
	$html = file_get_contents($site . '/docs/index.html');
	configExpect(preg_match('~<pre id="configuration">(.*?)</pre>~s', $html, $match), 1, 'Missing configuration probe');
	return [json_decode(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5), true, 512, JSON_THROW_ON_ERROR), $html];
}

foreach([['php', 'probe.php'], ['bash', 'probe.php'], ['php', 'probe.smgen.php']] as [$engine, $template])
{
	[$report, $html] = configBuild($engine, $template);
	foreach(['baseUrl' => 'https://production.example', 'productName' => 'Production', 'titlePrefix' => 'false', 'organization' => '', 'tagline' => '0', 'devPort' => 0, 'inheritCoreStatic' => false, 'searchEnabled' => false, 'rssFeeds' => null, 'llms' => false, 'opengraph' => ['og:title' => 'Caller title', 'og:locale' => 'fr_FR'], 'menuRegions' => ['header' => ['primary']]] as $name => $expected)
	{
		configExpect($report[$name], $expected, $engine . '/' . $template . ' typed ' . $name);
	}
	configExpect(array_slice($report['styles'], 0, 2), ['/caller.css', '/second.css'], 'JSON list wins over all lower layers');
	configExpect($report['menus']['primary']['showLabel'], false, 'Nested booleans survive shell files');
	configExpect(str_contains($html, 'property="og:locale" content="fr_FR"'), true, 'JSON Open Graph mapping renders');
	configExpect(str_contains($html, 'property="og:image"'), false, 'Overridden site mapping does not retain old image');
	[$report, $html] = configBuild($engine, $template, ['OPENGRAPH' => 'false', 'STYLES' => "/one.css\n/two.css\n", 'TITLE_PREFIX' => '']);
	configExpect($report['opengraph'], false, 'Boolean Open Graph override survives build');
	configExpect($report['titlePrefix'], '', 'Empty string survives build');
	configExpect(array_slice($report['styles'], 0, 2), ['/one.css', '/two.css'], 'Legacy newline lists survive build');
	configExpect(str_contains($html, 'property="og:'), false, 'False suppresses Open Graph tags');
	$previous = file_get_contents($site . '/docs/index.html');
	configBuild($engine, $template, ['OPENGRAPH' => '[invalid'], 'Invalid JSON in environment variable OPENGRAPH');
	configExpect(file_get_contents($site . '/docs/index.html'), $previous, 'Invalid environment preserves published output');
}

echo "PASS: canonical and typed configuration\n";
