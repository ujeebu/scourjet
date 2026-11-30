<?php
namespace Taphra;

/*

Taphra (https://github.com/taphra/taphra)

*/
class Config extends TaphraObject {
	
	/**
	 * Read a config value by dot-notation key: the part before the first dot
	 * names the file in app/Config/, the rest is the path inside it.
	 *
	 *   Config::get('app.email.smtp.host');   // one value from app.yml
	 *   Config::get('ai');                    // the whole of ai.yml as an array
	 *
	 * A key without a dot returns the whole file (see ConfigManager::all()),
	 * or $default when the file is missing or empty. The two legacy keys
	 * 'mode' and 'app_name' return the current mode and app.yml's app_name.
	 *
	 * @param string $key      Dot-notation key, or a bare file name.
	 * @param mixed  $default  Returned when the key is absent.
	 * @param bool   $nocache  Skip the config caches when the file is first loaded.
	 * @return mixed
	 */
	static function get(string $key, $default='', bool $nocache=false) {
		if ($key === 'mode') {
			return \Taphra\Framework::mode();
		}
		if ($key === 'app.key') {
			// app.yml's key, else APP_SECRET_KEY (from the environment or .env,
			// which composer create-project and `php taphra key:generate` write).
			$configured = \Taphra\Framework::getInstance()->getConfigManager('App', $nocache)->get('key', '');
			if (is_string($configured) && $configured !== '') {
				return $configured;
			}
			$secret = Env::get('APP_SECRET_KEY');
			return $secret !== null && $secret !== '' ? $secret : $default;
		}
		if ($key === 'app_name') {
			return \Taphra\Framework::getInstance()->getConfigManager('App', $nocache)->get('app_name', $default);
		}
		$dot = strpos($key, '.');
		if ($dot === false) {
			if ($key === '') {
				return $default;
			}
			$all = \Taphra\Framework::getInstance()->getConfigManager(ucfirst($key), $nocache)->all();
			return $all === [] ? $default : $all;
		}
		$file = substr($key, 0, $dot);
		$configClass = ucfirst($file);
		$configObj = \Taphra\Framework::getInstance()->getConfigManager($configClass,$nocache);
		$key = substr($key, $dot + 1);
		return $configObj->get($key,$default);
	}

	/**
	 * Set a runtime config value using dot-notation.
	 *
	 * The change is in-memory only — not persisted to YAML.
	 * Useful for overriding config values during tests or from bootstrap.
	 *
	 *   Config::set('databases.test_db.type', 'mysql');
	 *   Config::set('app.debug', true);
	 *
	 * @param string $key   Dot-notation key, e.g. "databases.test_db.host"
	 * @param mixed  $value Value to store.
	 */
	static function set(string $key, $value): void {
		$dot = strpos($key, '.');
		if ($dot === false) {
			// Top-level key with no sub-key — not a valid dot-notation path.
			throw new TaphraException("Config::set() requires a dot-notation key (e.g. 'databases.key'), got: '{$key}'");
		}
		$file       = substr($key, 0, $dot);
		$configClass = ucfirst($file);
		$configObj  = \Taphra\Framework::getInstance()->getConfigManager($configClass);
		$subKey     = substr($key, $dot + 1);
		$configObj->set($subKey, $value);
	}

	/**
	 * The whole of one config file as a flat map of dot-notation keys
	 * ('email.smtp.host' => value).
	 *
	 * @return array<string, mixed>
	 */
	static function getMap(string $configFile): array {
		$configObj = \Taphra\Framework::getInstance()->getConfigManager($configFile);
		return $configObj->getMap();
	}

	/**
	 * The nested YAML data of one config file as parsed, keyed by the file's
	 * base name (Router reads routes.yml this way).
	 */
	static function getRawMap(string $configFile): array {
		$configObj = \Taphra\Framework::getInstance()->getConfigManager($configFile);
		return $configObj->getRawMap();
	}
	
}
