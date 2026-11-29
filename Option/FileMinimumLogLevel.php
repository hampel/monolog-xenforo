<?php namespace Hampel\Monolog\Option;

use Hampel\Monolog\Config;
use Monolog\Logger;
use XF\Entity\Option;

/**
 * The lowest level written to the log file - `file.level` in config.php can set it.
 */
class FileMinimumLogLevel extends AbstractConfigurableOption
{
	/**
	 * The PSR-3 levels by Monolog's numeric value, which is what the level options store.
	 *
	 * Spelled out rather than read from Logger::getLevels(), which Monolog 3 removed - so under
	 * Monolog 3 that call would be a fatal error on the options page.
	 */
	public const LEVELS = [
		100 => 'Debug',
		200 => 'Info',
		250 => 'Notice',
		300 => 'Warning',
		400 => 'Error',
		500 => 'Critical',
		550 => 'Alert',
		600 => 'Emergency',
	];

	protected const DEPENDS_ON = 'file';
	/** @var 'file'|'email'|'slack' the config.php section whose `level` sets this option */
	protected const SECTION = 'file';
	protected const OPTION = 'monologFileMinimumLogLevel';
	/** @var key-of<self::LEVELS> */
	protected const DEFAULT_LEVEL = Logger::WARNING;

	/**
	 * The stored level, or the default for anything that is not one. The select offers only levels,
	 * but a save can arrive some other way, and Monolog 3 throws building a handler at a number
	 * that is not a level - which would stop every channel writing.
	 *
	 * @return key-of<self::LEVELS>
	 */
	public static function get()
	{
		$level = Config::level(static::SECTION);
		if ($level !== null)
		{
			return $level;
		}

		return Config::toLevel(\XF::options()->{static::OPTION}) ?? static::DEFAULT_LEVEL;
	}

	public static function lockedValue(): ?string
	{
		$level = Config::level(static::SECTION);

		return $level === null ? null : self::LEVELS[$level];
	}

	/**
	 * A number that is not a level is saved as the default, as get() would read it anyway.
	 *
	 * @param mixed $value
	 */
	protected static function verifyValue(&$value, Option $option): bool
	{
		$value = Config::toLevel($value) ?? static::DEFAULT_LEVEL;

		return true;
	}

	/**
	 * @param array<string, mixed> $htmlParams XenForo's inputName, listedHtml, hintHtml, explainHtml and the rest
	 */
	protected static function renderControl(Option $option, array $htmlParams): string
	{
		$value = $option->option_value ?: $option->default_value;

		return static::renderSelect($option, $htmlParams, self::LEVELS, $value);
	}
}
