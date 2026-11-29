<?php namespace Hampel\Monolog;

use XF\App;
use XF\Container;
use Hampel\Monolog\SubContainer\MonologApi;

class Listener
{
	/**
	 * @return void
	 */
	public static function appSetup(App $app)
	{
		$container = $app->container();

		$container['monolog'] = function(Container $c) use ($app)
		{
			$class = $app->extendClass(MonologApi::class);
			return new $class($c, $app);
		};
	}

	/**
	 * @return void
	 */
	public static function appAdminSetup(App $app)
	{
		$container = $app->container();

		$container->factory('monolog.test', function($class, array $params, Container $c) use ($app)
		{
			/** @var class-string<\Hampel\Monolog\Test\AbstractTest> $class */
			$class = \XF::stringToClass($class, '\%s\Test\%s');
			$class = $app->extendClass($class);

			array_unshift($params, $app);

			return $c->createObject($class, $params, true);
		}, false);
	}

	/**
	 * Tells Hampel/AdminApi which of this add-on's settings are secrets, so it can show the rest.
	 * On a forum without the Admin API nothing fires this, and nothing here depends on it.
	 *
	 * One secret, in two places: the Slack webhook, whose URL is the credential - whoever holds it
	 * can post to the channel. Everything else is a path, an address, a level, a format or a
	 * switch. `config.php`'s handlers, processors and formatter are closures, which the Admin API
	 * withholds as unrepresentable, so a key built into one cannot be read either way.
	 *
	 * @param array<string, array{options?: string[], config?: array<string, string[]>}> $declarations add-on id => ['options' => [...], 'config' => [...]]
	 * @return void
	 */
	public static function adminApiRedaction(array &$declarations)
	{
		$declarations['Hampel/Monolog'] = [
			'options' => ['monologSlack.webhook'],
			'config' => ['monolog' => ['monolog.slack.webhook']],
		];
	}

	/**
	 * Tells Hampel/AdminApi which of monolog:validate's checks it may run over HTTP, where it
	 * returns their outcomes and never their text. On a forum without the Admin API nothing fires
	 * this, and nothing here depends on it.
	 *
	 * Every check that only reads is marked `api`. Over HTTP the log file and deduplication checks
	 * run as the web server, which is the user that writes those files - a better answer than the
	 * command gives. The stack is declared without it: it calls config.php's factories, which are
	 * arbitrary code. The level sweep is not a check here at all, since it sends.
	 *
	 * @param array<string, array{class: class-string, checks: array<string, array{label: string, method: string, api?: bool}>}> $validators add-on id => ['class' => ..., 'checks' => [id => [...]]]
	 * @return void
	 */
	public static function adminApiValidate(array &$validators)
	{
		$validators['Hampel/Monolog'] = [
			'class' => \Hampel\Monolog\Check\HealthCheck::class,
			'checks' => [
				'environment' => ['label' => 'XenForo and Monolog versions', 'method' => 'environment', 'api' => true],
				'config_values' => ['label' => 'Logging settings in config.php', 'method' => 'configValues', 'api' => true],
				'email_level' => ['label' => 'Email alert level', 'method' => 'emailLevel', 'api' => true],
				'slack_level' => ['label' => 'Slack alert level', 'method' => 'slackLevel', 'api' => true],
				'deduplication' => ['label' => 'Alert deduplication store', 'method' => 'deduplication', 'api' => true],
				'log_file' => ['label' => 'Log file', 'method' => 'logFile', 'api' => true],
				'stack' => ['label' => 'Logging handlers and config.php factories', 'method' => 'stack'],
			],
		];
	}
}
