<?php
namespace Taphra;

/*

Taphra (http://www.taphra.com)

*/
class Config extends TaphraObject {
	
	/**
	 * 
	 * @param <type> $key
	 * @return <type> 
	 */
	static function get(string $key, $default='', bool $nocache=false) {
		if ($key == 'mode' || $key == 'app_name') {
			return AppConfigManager::get($key);
		}
		$file = substr($key,0,strpos($key,"."));
		$configClass = ucfirst($file);
		$configObj = getInstance()->getConfigManager($configClass,$nocache);
		$key = substr($key,strlen($file)+1);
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
		$configObj  = getInstance()->getConfigManager($configClass);
		$subKey     = substr($key, $dot + 1);
		$configObj->set($subKey, $value);
	}

	static function getMap(string $configFile): array {
		$configObj = getInstance()->getConfigManager($configFile);
		return $configObj->getMap();
	}

	static function getRawMap(string $configFile): array {
		$configObj = getInstance()->getConfigManager($configFile);
		return $configObj->getRawMap();
	}
	
}
