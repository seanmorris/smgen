<?php

namespace Smgen;

/**
 * Resolves project configuration for both the PHP engine and Bash bridge.
 */
final class Config
{
	public const SCALAR_KEYS = [
		'BASE_URL', 'OUTPUT_DIR', 'PAGES_DIR', 'TEMPLATE_DIR', 'STATIC_DIR', 'HELPERS_DIR',
		'DEFAULT_THEME', 'PRODUCT_NAME', 'ORGANIZATION', 'TAGLINE', 'TITLE_PREFIX', 'HIGHLIGHT_STYLE',
		'HEADER', 'FOOTER', 'DEV_PORT', 'INHERIT_CORE_STATIC', 'SEARCH_ENABLED', 'SEARCH_READER',
		'PHP', 'PANDOC', 'YQ', 'SMG_SEARCH', 'ASPELL', 'ASPELL_DICT',
		'SMGEN_ENVIRONMENT', 'environment', 'SMGEN_ENGINE', 'BUILD_JOBS',
	];

	public const LIST_KEYS = [
		'STYLES', 'INLINE_STYLES', 'SCRIPTS', 'DEFER_SCRIPTS', 'INLINE_SCRIPTS',
		'BODY_SCRIPTS', 'INLINE_BODY_SCRIPTS', 'CORE_ASSETS', 'NAVIGATION_WIDGETS', 'PLUGINS',
	];

	public const DEFAULTS = [
		'BASE_URL' => '',
		'OUTPUT_DIR' => './docs',
		'PAGES_DIR' => './pages',
		'TEMPLATE_DIR' => './templates',
		'STATIC_DIR' => './static',
		'HELPERS_DIR' => './helpers',
		'DEFAULT_THEME' => 'theme-default',
		'PRODUCT_NAME' => '',
		'ORGANIZATION' => '',
		'TAGLINE' => '',
		'TITLE_PREFIX' => '',
		'HIGHLIGHT_STYLE' => 'zenburn',
		'HEADER' => 'templates/header.php',
		'FOOTER' => 'templates/footer.php',
		'DEV_PORT' => 8000,
		'INHERIT_CORE_STATIC' => false,
		'SEARCH_ENABLED' => 'auto',
		'SEARCH_READER' => '/vendor/smgen-search/SearchReader.mjs',
		'PHP' => 'php',
		'PANDOC' => 'pandoc',
		'YQ' => 'yq',
		'SMG_SEARCH' => 'smgen-search',
		'ASPELL' => 'aspell',
		'ASPELL_DICT' => 'aspell.txt',
		'SMGEN_ENVIRONMENT' => '',
		'SMGEN_ENGINE' => 'php',
		'BUILD_JOBS' => 'auto',
		'STYLES' => [],
		'INLINE_STYLES' => [],
		'SCRIPTS' => [],
		'DEFER_SCRIPTS' => [],
		'INLINE_SCRIPTS' => [],
		'BODY_SCRIPTS' => [],
		'INLINE_BODY_SCRIPTS' => [],
		'CORE_ASSETS' => [],
		'NAVIGATION_WIDGETS' => ['tree'],
		'PLUGINS' => [],
		'MENUS' => [],
		'MENU_REGIONS' => [],
		'RSS_FEEDS' => [],
		'LLMS' => [],
		'OPENGRAPH' => true,
	];

	public const STRUCTURED_KEYS = ['MENUS', 'MENU_REGIONS', 'RSS_FEEDS', 'LLMS', 'OPENGRAPH'];

	/** Store typed settings alongside their origins and project directory. */
	private function __construct(
		private array $values,
		private array $sources,
		private string $projectDir,
	) {
	}

	/** Resolve normalized layers with whole-setting replacement at each boundary. */
	public static function load(string $projectDir, bool $readEnvironment = true, ?string $environment = null): self
	{
		$projectDir = realpath($projectDir) ?: $projectDir;
		$values = self::normalizeLayer(self::DEFAULTS, 'built-in configuration');
		$sources = array_fill_keys(array_keys($values), 'built-in configuration');
		$basePath = $projectDir . '/.smgen.yaml';
		$base = self::readYaml($basePath);
		$values = array_replace($values, $base);
		$sources = array_replace($sources, array_fill_keys(array_keys($base), $basePath));
		if($environment === null)
		{
			if($readEnvironment)
			{
				$selected = getenv('SMGEN_ENVIRONMENT');
				if($selected === false || $selected === '') $selected = getenv('environment');
				if($selected !== false && $selected !== '') $environment = $selected;
			}
			$environment ??= $values['smgenEnvironment'];
		}
		if($environment !== null && $environment !== '')
		{
			if(!preg_match('/^[A-Za-z0-9._-]+$/', (string) $environment))
			{
				throw new \RuntimeException('Invalid SMGEN_ENVIRONMENT: ' . $environment);
			}
			$path = $projectDir . '/.smgen.' . $environment . '.yaml';
			$layer = self::readYaml($path);
			$values = array_replace($values, $layer);
			$sources = array_replace($sources, array_fill_keys(array_keys($layer), $path));
		}
		if($readEnvironment)
		{
			$processEnvironment = getenv();
			foreach(array_keys(self::DEFAULTS) as $name)
			{
				$override = self::environmentOverride($name, $processEnvironment, $projectDir);
				if($override === null) continue;
				$key = self::canonicalName($name);
				$values[$key] = $override['value'];
				$sources[$key] = $override['source'];
			}
		}
		return new self($values, $sources, $projectDir);
	}

	/** Map registered uppercase names and legacy aliases to canonical setting names. */
	public static function canonicalName(string $name): string
	{
		static $aliases = null;
		if($aliases === null)
		{
			$aliases = ['environment' => 'smgenEnvironment'];
			foreach(array_keys(self::DEFAULTS) as $key)
			{
				$canonical = lcfirst(str_replace(' ', '', ucwords(strtolower(str_replace('_', ' ', $key)))));
				$aliases[$key] = $canonical;
			}
		}
		return $aliases[$name] ?? $name;
	}

	/** Find the uppercase environment name without changing custom setting names. */
	public static function environmentName(string $name): string
	{
		static $names = null;
		if($names === null)
		{
			$names = [];
			foreach(array_keys(self::DEFAULTS) as $key) $names[self::canonicalName($key)] = $key;
		}
		return $names[self::canonicalName($name)] ?? $name;
	}

	/** Normalize only registered top-level keys and reject ambiguous aliases. */
	public static function normalizeLayer(array $layer, string $source): array
	{
		$values = [];
		$originalNames = [];
		foreach($layer as $name => $value)
		{
			$key = self::canonicalName((string) $name);
			if(array_key_exists($key, $values))
			{
				throw new \RuntimeException('Duplicate configuration aliases ' . $originalNames[$key] . ' and ' . $name . ' in ' . $source . '. Use only ' . $key . '.');
			}
			$originalNames[$key] = $name;
			$values[$key] = self::validate($key, $value, $source);
		}
		return $values;
	}

	/** Parse an optional YAML mapping and normalize its registered keys once. */
	public static function readYaml(string $path): array
	{
		if(!is_file($path)) return [];
		if(!function_exists('yaml_parse_file'))
		{
			throw new \RuntimeException('The PHP YAML extension is required to read ' . $path . '.');
		}
		set_error_handler(static function(int $severity, string $message) use ($path): never {
			throw new \RuntimeException('Invalid YAML in ' . $path . ': ' . $message);
		});
		try
		{
			$value = yaml_parse_file($path);
		}
		finally
		{
			restore_error_handler();
		}
		if($value === null) return [];
		if(!is_array($value) || ($value !== [] && array_is_list($value)))
		{
			throw new \RuntimeException('Configuration must be a YAML mapping: ' . $path);
		}
		return self::normalizeLayer($value, $path);
	}

	/** Decode environment strings according to the declared setting type. */
	public static function decodeEnvironment(string $name, string $value): mixed
	{
		$name = self::environmentName($name);
		$source = 'environment variable ' . $name;
		if(in_array($name, self::LIST_KEYS, true))
		{
			$trimmed = trim($value);
			if(str_starts_with($trimmed, '[') || str_starts_with($trimmed, '{') || $trimmed === 'null')
			{
				$decoded = self::decodeJson($value, $source);
				if($decoded !== null && !is_array($decoded))
				{
					throw new \RuntimeException($name . ' must be a list. Source: ' . $source);
				}
				$value = self::jsonArrays($decoded);
			}
			else
			{
				$value = rtrim($value, "\r\n");
				$value = $value === '' ? [] : explode("\n", $value);
			}
		}
		elseif(in_array($name, self::STRUCTURED_KEYS, true))
		{
			$decoded = self::decodeJson($value, $source);
			if(is_array($decoded))
			{
				throw new \RuntimeException($name . ' must be a mapping' . ($name === 'OPENGRAPH' ? ' or boolean' : '') . '. Source: ' . $source);
			}
			$value = self::jsonArrays($decoded);
		}
		return self::validate($name, $value, $source);
	}

	/** Convert JSON objects recursively while preserving every authored nested key. */
	private static function jsonArrays(mixed $value): mixed
	{
		return is_object($value) || is_array($value) ? array_map(self::jsonArrays(...), (array) $value) : $value;
	}

	/** Decode structured environment values with setting-specific error context. */
	private static function decodeJson(string $value, string $source): mixed
	{
		try
		{
			return json_decode($value, false, 512, JSON_THROW_ON_ERROR);
		}
		catch(\JsonException $exception)
		{
			throw new \RuntimeException('Invalid JSON in ' . $source . ': ' . $exception->getMessage(), 0, $exception);
		}
	}

	/** Validate top-level shapes while leaving nested schemas to their consumers. */
	private static function validate(string $name, mixed $value, string $source): mixed
	{
		$name = self::environmentName($name);
		$error = null;
		if(in_array($name, self::LIST_KEYS, true))
		{
			if($value === null || $value === '') return [];
			if(is_string($value)) return explode("\n", rtrim($value, "\r\n"));
			if(!is_array($value) || !array_is_list($value)) $error = 'must be a list.';
		}
		elseif(in_array($name, self::STRUCTURED_KEYS, true))
		{
			if($name === 'OPENGRAPH' && is_bool($value)) return $value;
			if($name !== 'OPENGRAPH' && $value === null) return null;
			if($name === 'LLMS' && ($value === false || $value === '')) return $value;
			if(!is_array($value) || ($value !== [] && array_is_list($value)))
			{
				$error = $name === 'OPENGRAPH' ? 'must be a mapping or boolean.' : 'must be a mapping.';
			}
		}
		elseif(in_array($name, ['INHERIT_CORE_STATIC', 'SEARCH_ENABLED'], true))
		{
			if(is_string($value)) $value = strtolower(trim($value));
			if($name === 'SEARCH_ENABLED' && $value === 'auto') return 'auto';
			if(in_array($value, [true, 1, '1', 'true', 'yes'], true)) return true;
			if(in_array($value, [false, 0, '0', 'false', 'no'], true)) return false;
			$error = $name === 'SEARCH_ENABLED' ? 'must be auto, 1, or 0.' : 'must be a boolean (true, false, 1, or 0).';
		}
		elseif($name === 'DEV_PORT' || $name === 'BUILD_JOBS')
		{
			if(is_string($value)) $value = trim($value);
			if($name === 'BUILD_JOBS' && ($value === 'auto' || $value === '')) return 'auto';
			if(is_int($value) || (is_string($value) && preg_match('/^[0-9]+$/D', $value)))
			{
				$integer = filter_var(is_string($value) ? (ltrim($value, '0') ?: '0') : $value, FILTER_VALIDATE_INT);
				if($integer !== false && $integer >= ($name === 'BUILD_JOBS' ? 1 : 0)) return $integer;
			}
			$error = $name === 'BUILD_JOBS' ? 'must be "auto" or a positive integer: ' . (is_scalar($value) ? $value : get_debug_type($value)) : 'must be a nonnegative integer.';
		}
		elseif(array_key_exists($name, self::DEFAULTS) && $value !== null && !is_scalar($value))
		{
			$error = 'must be a scalar value.';
		}
		if($error !== null) throw new \RuntimeException($name . ' ' . $error . ' Source: ' . $source);
		return $value;
	}

	/** Read an override while recovering typed values mirrored through shell variables. */
	public static function environmentOverride(string $name, array $environment, string $projectDir): ?array
	{
		$key = self::canonicalName($name);
		$name = self::environmentName($name);
		if($name === 'SMGEN_ENVIRONMENT' && ($environment[$name] ?? '') === '' && ($environment['environment'] ?? '') !== '') $name = 'environment';
		if(!array_key_exists($name, $environment)) return null;
		$value = $environment[$name];
		static $previousSnapshot = null, $snapshot = [];
		$rawSnapshot = $environment['SMGEN_CONFIG_SNAPSHOT'] ?? '';
		if($rawSnapshot !== $previousSnapshot)
		{
			$snapshot = json_decode($rawSnapshot, true) ?: [];
			$previousSnapshot = $rawSnapshot;
		}
		$forced = explode(' ', $environment['SMGEN_CONFIG_OVERRIDES'] ?? '');
		if(($snapshot['projectDir'] ?? null) === (realpath($projectDir) ?: $projectDir)
			&& !in_array($name, $forced, true)
			&& array_key_exists($name, $snapshot['exports'] ?? [])
			&& $snapshot['exports'][$name] === $value)
		{
			// Initial mirrors are not overrides: a shell file may have selected
			// another YAML environment. Resolved mirrors recover exact PHP types.
			if(!($snapshot['resolved'] ?? false)) return null;
			return ['value' => $snapshot['values'][$key], 'source' => $snapshot['sources'][$key]];
		}
		return ['value' => self::decodeEnvironment($name, $value), 'source' => 'environment variable ' . $name];
	}

	/** Read a typed setting through either its canonical name or compatibility alias. */
	public function get(string $name, mixed $default = null): mixed
	{
		$name = self::canonicalName($name);
		return array_key_exists($name, $this->values) ? $this->values[$name] : $default;
	}

	/** Identify the source of a resolved setting for validation diagnostics. */
	public function source(string $name): string
	{
		return $this->sources[self::canonicalName($name)] ?? 'built-in configuration';
	}

	/** Return a validated snapshot with one canonical setting replaced. */
	public function with(string $name, mixed $value): self
	{
		$name = self::canonicalName($name);
		return new self(array_replace($this->values, [$name => self::validate($name, $value, 'runtime configuration')]), array_replace($this->sources, [$name => 'runtime configuration']), $this->projectDir);
	}

	/** Return all typed settings under their canonical names. */
	public function all(): array
	{
		return $this->values;
	}

	/** Encode compatible shell values with a lossless snapshot for PHP consumers. */
	public function environment(bool $resolved = true): array
	{
		$exports = [];
		foreach(array_keys(self::DEFAULTS) as $name)
		{
			$value = $this->get($name);
			if(in_array($name, self::STRUCTURED_KEYS, true))
			{
				$exports[$name] = json_encode(is_array($value) ? (object) $value : $value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
			}
			elseif(is_array($value))
			{
				$scalar = count(array_filter($value, 'is_scalar')) === count($value);
				$exports[$name] = $scalar ? implode("\n", array_map('strval', $value)) : json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
			}
			else $exports[$name] = is_bool($value) ? ($value ? '1' : '0') : (string) ($value ?? '');
			if(str_contains($exports[$name], "\0")) throw new \RuntimeException($name . ' cannot contain NUL bytes.');
		}
		$exports['environment'] = $exports['SMGEN_ENVIRONMENT'];
		return array_replace(getenv(), $exports, [
			'SMGEN_CONFIG_OVERRIDES' => '',
			'SMGEN_CONFIG_SNAPSHOT' => json_encode(['projectDir' => $this->projectDir, 'resolved' => $resolved, 'values' => $this->values, 'sources' => $this->sources, 'exports' => $exports], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
		]);
	}

	/** Export NUL-delimited records before or after shell configuration is applied. */
	public static function shellRecords(string $projectDir, ?string $environment, ?string $engineOverride = null, bool $resolve = false): array
	{
		$config = self::load($projectDir, $resolve, $environment);
		if($engineOverride !== null && $engineOverride !== '') $config = $config->with('SMGEN_ENGINE', $engineOverride);
		if($resolve && $config->get('SMGEN_ENGINE') === 'bash')
		{
			$config = $config->with('PLUGINS', (new PluginRegistry($projectDir, $config->get('PLUGINS')))->manifestPaths());
		}
		$exported = $config->environment($resolve);
		$records = [];
		foreach(array_merge(self::SCALAR_KEYS, self::LIST_KEYS, self::STRUCTURED_KEYS, ['SMGEN_CONFIG_SNAPSHOT', 'SMGEN_CONFIG_OVERRIDES']) as $name)
		{
			$records[] = ['set', $name, $exported[$name]];
		}
		return $records;
	}
}
