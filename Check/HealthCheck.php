<?php namespace Hampel\Monolog\Check;

use Hampel\Monolog\Cli\Command\Config as ConfigCommand;
use Hampel\Monolog\Config as MonologConfig;
use Hampel\Monolog\Option\EmailMinimumLogLevel;
use Hampel\Monolog\Option\FileMinimumLogLevel;
use Hampel\Monolog\Option\LogFile;
use Hampel\Monolog\Option\LogFormat;
use Hampel\Monolog\Option\SendEmail;
use Hampel\Monolog\Option\SlackMinimumLogLevel;
use Hampel\Monolog\Option\SlackWebhook;
use Hampel\Monolog\SubContainer\MonologApi;
use Monolog\Formatter\FormatterInterface;
use Monolog\Handler\HandlerInterface;
use XF\App;

/**
 * The checks monolog:validate reports, kept apart from the command so that it is one caller of
 * them and not the only one.
 *
 * **Each check returns rows of `[outcome, label, detail]`**, where the outcome is ok, warn, fail or
 * skip - the lines the command prints. The other caller is an admin API add-on answering the
 * `hampel_admin_api_validate` event, which runs the checks `Listener::adminApiValidate()` declares
 * and returns only the outcomes, never a label or a detail. One class is what stops the two
 * drifting apart.
 *
 * **Every check but stack() only reads**, which is what lets them run over an API. stack() calls
 * config.php's factories, which are arbitrary code, so it is declared as one the API must not run.
 * The level sweep is not here at all: it sends, so it is the command's alone.
 *
 * A check that throws is the caller's to report: the command logs it and prints a failure.
 * `get*` methods are helpers for the command, not checks.
 */
class HealthCheck
{
	public const OK = 'ok';
	public const WARN = 'warn';
	public const FAIL = 'fail';
	public const SKIP = 'skip';

	/** @var App */
	protected $app;

	public function __construct(App $app)
	{
		$this->app = $app;
	}

	/**
	 * @return array<int, array{string, string, string}>
	 */
	public function environment(): array
	{
		return [
			MonologApi::isTestedOnThisXenForo()
				? [self::OK, 'XenForo', \XF::$version]
				: [self::WARN, 'XenForo', \XF::$version . ' - this version of the add-on has not been tested on it'],
			[self::OK, 'Monolog', ConfigCommand::monologVersion()],
		];
	}

	/**
	 * A config.php value that cannot be used is ignored and its option decides - which is safe, and
	 * also a setting someone wrote that is doing nothing.
	 *
	 * @return array<int, array{string, string, string}>
	 */
	public function configValues(): array
	{
		if (!MonologConfig::all())
		{
			return [[self::SKIP, "\$config['monolog']", 'not set - the options page decides everything']];
		}

		$rows = [];
		foreach (['file', 'email', 'slack'] AS $section)
		{
			$value = MonologConfig::get($section, 'level');
			if ($value !== null && MonologConfig::toLevel($value) === null)
			{
				$rows[] = [self::WARN, "{$section}.level", var_export($value, true) . ' is not a level - the option decides'];
			}
		}

		foreach (['file', 'email', 'slack'] AS $section)
		{
			$channels = MonologConfig::get($section, 'channels');
			if ($channels !== null && !is_array($channels))
			{
				$rows[] = [self::WARN, "{$section}.channels", 'is not an array of channel => level - ignored'];
				continue;
			}

			foreach (MonologConfig::invalidChannelLevels($section) AS $channel => $value)
			{
				$rows[] = [self::WARN, "{$section}.channels", var_export($channel, true) . ' => ' . var_export($value, true)
					. " is not a level - that channel takes the {$section} level"];
			}
		}

		$format = MonologConfig::get('file', 'format');
		if ($format !== null && !in_array($format, LogFormat::FORMATS, true))
		{
			$rows[] = [self::WARN, 'file.format', var_export($format, true) . " is not 'line' or 'json' - the option decides"];
		}

		$dedup = MonologConfig::get('email', 'dedup');
		if ($dedup !== null && !(is_int($dedup) && $dedup >= 0))
		{
			$rows[] = [self::WARN, 'email.dedup', var_export($dedup, true) . ' is not a whole number of seconds - the option decides'];
		}

		$webhook = MonologConfig::get('slack', 'webhook');
		if ($webhook !== null && !(is_string($webhook) && SlackWebhook::isWebhookUrl($webhook)))
		{
			$rows[] = [self::WARN, 'slack.webhook', 'is not an https URL - Slack is off'];
		}

		$slackDedup = MonologConfig::get('slack', 'dedup');
		if ($slackDedup !== null && !(is_int($slackDedup) && $slackDedup >= 0))
		{
			$rows[] = [self::WARN, 'slack.dedup', var_export($slackDedup, true) . ' is not a whole number of seconds - '
				. MonologApi::SLACK_DEDUP . ' is used'];
		}

		return $rows ?: [[self::OK, "\$config['monolog']", 'every value is usable']];
	}

	/**
	 * Email is for alerts. Below Warning it carries the routine records add-ons log - jobs run,
	 * mail sent - so every request that logs anything sends one, and a mail transport that logs its
	 * own sends adds one more. A warning, not a failure: it works, and a deliberate test at Debug
	 * should still pass.
	 *
	 * @return array<int, array{string, string, string}>
	 */
	public function emailLevel(): array
	{
		if (!SendEmail::isEnabled())
		{
			return [[self::SKIP, 'email level', 'email is off']];
		}

		$level = EmailMinimumLogLevel::get();
		$name = FileMinimumLogLevel::LEVELS[$level];

		$rows = [$level < 300
			? [self::WARN, 'email level', "{$name} - every record at {$name} or above is emailed; Error is the usual level for email"]
			: [self::OK, 'email level', "{$name}, to " . SendEmail::getAddress()]];

		foreach (MonologConfig::channelLevels('email') AS $channel => $channelLevel)
		{
			if ($channelLevel < 300)
			{
				$at = FileMinimumLogLevel::LEVELS[$channelLevel];
				$rows[] = [self::WARN, 'email level', "{$channel} at {$at} - every {$channel} record at {$at} or above is emailed"];
			}
		}

		return $rows;
	}

	/**
	 * Slack, like email, is for alerts - and every record posted is a message in a channel people
	 * read. The webhook is never in a row: it is a credential.
	 *
	 * @return array<int, array{string, string, string}>
	 */
	public function slackLevel(): array
	{
		if (!SlackWebhook::isEnabled())
		{
			return [[self::SKIP, 'slack level', 'Slack is off']];
		}

		$level = SlackMinimumLogLevel::get();
		$name = FileMinimumLogLevel::LEVELS[$level];

		$rows = [$level < 300
			? [self::WARN, 'slack level', "{$name} - every record at {$name} or above is posted; Error is the usual level for Slack"]
			: [self::OK, 'slack level', "{$name}, to the webhook at " . parse_url(SlackWebhook::getWebhook(), PHP_URL_HOST)]];

		foreach (MonologConfig::channelLevels('slack') AS $channel => $channelLevel)
		{
			if ($channelLevel < 300)
			{
				$at = FileMinimumLogLevel::LEVELS[$channelLevel];
				$rows[] = [self::WARN, 'slack level', "{$channel} at {$at} - every {$channel} record at {$at} or above is posted"];
			}
		}

		return $rows;
	}

	/**
	 * Email and Slack each keep a file of what they have already sent. The handler reads and writes
	 * it silently, so that its own bookkeeping can never take a page down - which means a store it
	 * cannot write fails open, with no error: every record looks new, and every request that logs
	 * an error sends. A warning, since logging still works.
	 *
	 * @return array<int, array{string, string, string}>
	 */
	public function deduplication(): array
	{
		$outputs = array_keys(array_filter(['email' => SendEmail::isEnabled(), 'slack' => SlackWebhook::isEnabled()]));
		if (!$outputs)
		{
			return [[self::SKIP, 'deduplication', 'email and Slack are off']];
		}

		$as = $this->asUser();
		$rows = [];
		foreach ($outputs AS $output)
		{
			$store = MonologApi::deduplicationStore($output);
			// an existing store has to be writable itself; a new one needs its directory
			$target = file_exists($store) ? $store : dirname($store);

			$rows[] = is_writable($target)
				? [self::OK, 'deduplication', "{$target} is writable{$as}"]
				: [self::WARN, 'deduplication', "{$target} is not writable{$as} - every repeat will be sent by {$output}"];
		}

		return $rows;
	}

	/**
	 * Whether the log file can be written - or, if it does not exist yet, created. Checked as the
	 * user running the check: from the command that is usually not the web server's, and over an
	 * API it is.
	 *
	 * @return array<int, array{string, string, string}>
	 */
	public function logFile(): array
	{
		$path = LogFile::path();
		if ($path === null)
		{
			return [[self::SKIP, 'log file', 'file logging is off']];
		}

		if ($this->isStream($path))
		{
			return [[self::SKIP, 'log file', "{$path} is a stream, not a file - nothing to check"]];
		}

		$as = $this->asUser();

		if (file_exists($path))
		{
			if (is_dir($path))
			{
				return [[self::FAIL, 'log file', "{$path} is a directory"]];
			}

			return [is_writable($path)
				? [self::OK, 'log file', "{$path} is writable{$as}"]
				: [self::FAIL, 'log file', "{$path} is not writable{$as}"]];
		}

		// the stream handler creates the file, and any missing directories, on its first write
		$dir = dirname($path);
		while (!file_exists($dir) && dirname($dir) !== $dir)
		{
			$dir = dirname($dir);
		}

		return [is_dir($dir) && is_writable($dir)
			? [self::OK, 'log file', "{$path} does not exist yet; {$dir} is writable{$as}"]
			: [self::FAIL, 'log file', "{$path} cannot be created - {$dir} is not writable{$as}"]];
	}

	/**
	 * Builds the logger every channel shares, then each config.php factory on its own, so a bad
	 * entry is named rather than only logged. **Not safe to run over an API**: a factory is
	 * config.php's code, and can do anything.
	 *
	 * @return array<int, array{string, string, string}>
	 */
	public function stack(): array
	{
		/** @var \Hampel\Monolog\SubContainer\MonologApi $monolog XenForo's container is untyped */
		$monolog = $this->app->get('monolog');
		$logger = $monolog->channel('monolog-validate');
		$handlers = $logger instanceof \Monolog\Logger ? $logger->getHandlers() : [];
		// works now and bites later: nothing is broken, and the first error on this forum is lost
		$rows = [$handlers
			? [self::OK, 'logger', count($handlers) . ' handler(s) on every channel']
			: [self::WARN, 'logger', 'no handlers - the log file, email and Slack are all off, so records go nowhere']];

		$factories = [
			'handlers' => [(array) (MonologConfig::get('handlers') ?? []), HandlerInterface::class],
			'processors' => [(array) (MonologConfig::get('processors') ?? []), null],
		];
		$formatter = MonologConfig::get('file', 'formatter');
		if ($formatter !== null)
		{
			$factories['file.formatter'] = [[$formatter], FormatterInterface::class];
		}

		$any = false;
		foreach ($factories AS $key => [$entries, $type])
		{
			foreach ($entries AS $i => $factory)
			{
				$any = true;
				$label = count($entries) > 1 ? "{$key} #" . ($i + 1) : $key;
				$rows[] = $this->factory($label, $factory, $type);
			}
		}

		if (!$any)
		{
			$rows[] = [self::SKIP, 'config.php factories', 'none - no handlers, processors or formatter set there'];
		}

		return $rows;
	}

	/**
	 * The log file the level sweep counts lines in: null when file logging is off, the path is a
	 * stream, or it is a directory - the cases where logFile() has nothing to count.
	 */
	public function getLogFilePath(): ?string
	{
		$path = LogFile::path();
		if ($path === null || $this->isStream($path) || is_dir($path))
		{
			return null;
		}

		return $path;
	}

	/**
	 * @return array{string, string, string}
	 * @param mixed $factory a config.php entry, which should be a callable and may not be
	 */
	protected function factory(string $label, $factory, ?string $type): array
	{
		if (!is_callable($factory))
		{
			return [self::FAIL, $label, 'not callable - it is skipped'];
		}

		$built = call_user_func($factory);
		$valid = $type === null ? is_callable($built) : $built instanceof $type;
		$name = is_object($built) ? get_class($built) : gettype($built);

		return $valid
			? [self::OK, $label, $name]
			: [self::FAIL, $label, "builds {$name}, which is not usable - it is skipped"];
	}

	protected function isStream(string $path): bool
	{
		return (bool) preg_match('#^[a-z][a-z0-9+.-]*://#i', $path);
	}

	protected function asUser(): string
	{
		$user = function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '') : '';

		return $user !== '' ? " (as {$user} - the web server may run as another user)" : '';
	}
}
