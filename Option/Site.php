<?php namespace Hampel\Monolog\Option;

use Hampel\Monolog\Config;
use Hampel\Monolog\Processor\ContextProcessor;
use XF\Entity\Option;

/**
 * The name JSON records carry in `extra.site` - `site` in config.php can set it. Empty means the
 * board URL's host, without a leading `www.`.
 */
class Site extends AbstractConfigurableOption
{
	public static function get(): string
	{
		$site = Config::string('site') ?? (string) (\XF::options()->monologSite ?? '');

		$boardUrl = \XF::options()->boardUrl;

		return $site !== '' ? $site : ContextProcessor::siteFromBoardUrl(is_string($boardUrl) ? $boardUrl : '');
	}

	public static function lockedValue(): ?string
	{
		return Config::string('site');
	}

	/**
	 * @param array<string, mixed> $htmlParams XenForo's inputName, listedHtml, hintHtml, explainHtml and the rest
	 */
	protected static function renderControl(Option $option, array $htmlParams): string
	{
		return static::renderTextBox($option, $htmlParams);
	}
}
