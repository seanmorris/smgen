<?php

require_once dirname(__DIR__) . '/src/autoload.php';

use Smgen\Config;

const DEFAULTS = Config::DEFAULTS;
const LIST_CONFIG_KEYS = Config::LIST_KEYS;

/** Decode legacy environment values through the shared configuration schema. */
function normalizeConfigValue($name, $value)
{
	return is_string($value) ? Config::decodeEnvironment($name, $value) : $value;
}

/** Read normalized project settings through the shared YAML loader. */
function readYamlConfig($path)
{
	return Config::readYaml($path);
}

/** Read canonical or legacy settings, including current per-page overrides. */
function getConf($name, &$source = null)
{
	static $configurations = [];
	$projectDir = getcwd();
	$environment = getenv();
	$override = Config::environmentOverride($name, $environment, $projectDir);
	if($override !== null)
	{
		$source = $override['source'];
		return $override['value'];
	}
	$selectedEnvironment = $environment['SMGEN_ENVIRONMENT'] ?? '';
	if($selectedEnvironment === '') $selectedEnvironment = $environment['environment'] ?? '';
	$key = $projectDir . "\0" . $selectedEnvironment;
	$config = $configurations[$key] ??= Config::load($projectDir, false, $selectedEnvironment === '' ? null : $selectedEnvironment);
	$source = $config->source($name);
	return $config->get($name);
}
