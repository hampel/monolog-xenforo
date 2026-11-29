<?php namespace Hampel\Monolog\Option;

use Hampel\Monolog\Config;
use XF\Entity\Option;

/**
 * Seconds before an identical record is emailed again - `email.dedup` in config.php can set it.
 */
class EmailDeduplicationTimeout extends AbstractConfigurableOption
{
	protected const DEPENDS_ON = 'email';

	/** The option's own default, for a forum where the option row is missing. */
	private const DEFAULT_SECONDS = 300;

	/**
	 * @return int seconds
	 */
	public static function get()
	{
		return self::configured() ?? \XF::options()->monologEmailDeduplicationTimeout ?? self::DEFAULT_SECONDS;
	}

	public static function lockedValue(): ?string
	{
		$seconds = self::configured();

		return $seconds === null ? null : (string) $seconds;
	}

	/**
	 * @param array<string, mixed> $htmlParams XenForo's inputName, listedHtml, hintHtml, explainHtml and the rest
	 */
	protected static function renderControl(Option $option, array $htmlParams): string
	{
		return static::renderNumberBox($option, $htmlParams);
	}

	private static function configured(): ?int
	{
		$value = Config::get('email', 'dedup');

		return is_int($value) && $value >= 0 ? $value : null;
	}
}
