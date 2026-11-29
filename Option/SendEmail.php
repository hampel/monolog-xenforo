<?php namespace Hampel\Monolog\Option;

use Hampel\Monolog\Config;
use XF\Entity\Option;

/**
 * Whether to email log records, and to whom - `email` in config.php can set both.
 */
class SendEmail extends AbstractConfigurableOption
{
	/**
	 * @return bool
	 */
	public static function isEnabled()
	{
		return Config::enabled('email') ?? !empty(\XF::options()->monologSendEmail['enabled']);
	}

	/**
	 * @return string
	 */
	public static function getAddress()
	{
		if (!self::isEnabled()) return '';

		$email = Config::string('email', 'to') ?? (\XF::options()->monologSendEmail['email'] ?? '');

		if (!empty($email))
		{
			return $email;
		}

		$contact = \XF::options()->contactEmailAddress;

		return is_string($contact) ? $contact : '';
	}

	public static function lockedValue(): ?string
	{
		$enabled = Config::enabled('email');
		if ($enabled === false)
		{
			return (string) \XF::phrase('disabled');
		}

		return Config::string('email', 'to') ?? ($enabled ? (string) \XF::phrase('enabled') : null);
	}

	/**
	 * @param array<string, mixed> $htmlParams XenForo's inputName, listedHtml, hintHtml, explainHtml and the rest
	 */
	protected static function renderControl(Option $option, array $htmlParams): string
	{
		return static::renderOnOffTextBox(
			$option, $htmlParams, 'enabled', 'email', '', (string) \XF::phrase('monolog_enter_recipient_email')
		);
	}
}
