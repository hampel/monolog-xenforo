<?php namespace Hampel\Monolog\Cli\Command;

use Hampel\Monolog\Check\HealthCheck;
use Hampel\Monolog\Cli\RendersReport;
use Hampel\Monolog\Config as MonologConfig;
use Hampel\Monolog\Option\EmailMinimumLogLevel;
use Hampel\Monolog\Option\FileMinimumLogLevel;
use Hampel\Monolog\Option\SendEmail;
use Hampel\Monolog\Option\SlackMinimumLogLevel;
use Hampel\Monolog\Option\SlackWebhook;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Whether this forum can actually log what it is configured to: the log file can be written, the
 * stack builds, and a record at every level lands where the levels say it should.
 *
 * The checks are Check\HealthCheck's, which an admin API add-on can also run; this command renders
 * them, and owns the level sweep, which sends and so is nobody else's to run.
 *
 * The level sweep writes one record at each of the eight levels to the `monolog-validate` channel.
 * That is a send - it reaches the log file, the email recipient and any handler config.php adds -
 * and it is the only proof that a level threshold and a destination both work, so it runs by
 * default. --unattended skips it, for a deploy or cron gate nobody is watching; the checks that
 * are facts about the configuration still run.
 *
 * Exit code: 1 if any check failed, 0 otherwise - a warning does not fail, so a gate can rely on it.
 * --strict makes a warning exit 2, for a monitor that wants to hear of one; it changes nothing
 * else, so a monitor passes --unattended as well.
 */
class Validate extends Command
{
	use RendersReport;

	private const LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

	/**
	 * @return void
	 */
	protected function configure()
	{
		$this
			->setName('monolog:validate')
			->setDescription('Check that logging works: the log file, the handlers, and a record at every level')
			->addOption('unattended', null, InputOption::VALUE_NONE,
				'Skip the level sweep, which writes and emails records - for a gate nobody is watching')
			->addOption('strict', null, InputOption::VALUE_NONE,
				'Exit 2 when there are warnings and no failures, instead of 0');
	}

	protected function errorLogPrefix(): string
	{
		return 'Monolog: ';
	}

	protected function execute(InputInterface $input, OutputInterface $output)
	{
		$this->report = $output;
		$unattended = (bool) $input->getOption('unattended');
		$checks = new HealthCheck(\XF::app());

		$this->checkSection('Environment');
		$this->rows('environment', [$checks, 'environment']);

		// facts about the configuration: these report under --unattended too, so they stay above it
		$this->checkSection('config.php');
		$this->rows("\$config['monolog']", [$checks, 'configValues']);

		$this->checkSection('Email');
		$this->rows('email level', [$checks, 'emailLevel']);

		$this->checkSection('Slack');
		$this->rows('slack level', [$checks, 'slackLevel']);

		$this->checkSection('Deduplication');
		$this->rows('deduplication', [$checks, 'deduplication']);

		$this->checkSection('Log file');
		$this->rows('log file', [$checks, 'logFile']);

		$this->checkSection('Stack');
		$this->rows('stack', [$checks, 'stack']);

		$this->checkSection('Level sweep');
		if ($unattended)
		{
			$this->checkSkip('level sweep', 'skipped - --unattended');
		}
		else
		{
			$this->probe('level sweep', function () use ($checks)
			{
				$this->sweep($checks->getLogFilePath());
			});
		}

		$this->report->writeln('');
		if ($this->checksFailed())
		{
			$this->report->writeln('<error>Validation failed - logging is not working as configured</error>');
		}
		else
		{
			$this->report->writeln($this->checksWarned() ? '<comment>Validated, with warnings</comment>' : '<info>Validated</info>');
		}

		return $this->checkExitCode((bool) $input->getOption('strict'));
	}

	/**
	 * Prints one check's rows. A check that throws is logged and printed as a failure under the
	 * label given here, by probe(), so no check can end the run.
	 *
	 * @param callable(): array<int, array{string, string, string}> $check
	 */
	private function rows(string $label, callable $check): void
	{
		foreach ($this->probe($label, $check) ?? [] AS [$outcome, $rowLabel, $detail])
		{
			switch ($outcome)
			{
				case HealthCheck::OK: $this->checkOk($rowLabel, $detail); break;
				case HealthCheck::WARN: $this->checkWarn($rowLabel, $detail); break;
				case HealthCheck::FAIL: $this->checkFail($rowLabel, $detail); break;
				default: $this->checkSkip($rowLabel, $detail);
			}
		}
	}

	/**
	 * One record at each level, tagged with this run's id so the email deduplication cannot
	 * suppress it as a repeat of an earlier run. Proves the levels by counting what reached the
	 * log file; reports what was emailed, since only its arrival proves delivery.
	 */
	private function sweep(?string $path): void
	{
		$run = bin2hex(random_bytes(4));
		$db = \XF::db();
		$lastError = $db->fetchOne('SELECT MAX(error_id) FROM xf_error_log');
		$errorsBefore = is_numeric($lastError) ? (int) $lastError : 0;
		$offset = $path !== null && is_file($path) ? (int) filesize($path) : 0;

		/** @var \Hampel\Monolog\SubContainer\MonologApi $monolog XenForo's container is untyped */
		$monolog = \XF::app()->get('monolog');
		$logger = $monolog->channel('monolog-validate');
		if (!$logger instanceof \Monolog\Logger)
		{
			throw new \LogicException('the monolog-validate channel is not a Monolog logger');
		}
		foreach (self::LEVELS AS $level)
		{
			$logger->log($level, "monolog:validate {$run}: {$level}", ['event' => 'monolog.validate', 'probe' => true, 'run' => $run]);
		}
		$logger->close(); // the email is sent here, as at the end of a request

		$this->checkOk('records', count(self::LEVELS) . " written to monolog-validate, run {$run}");

		if ($path === null)
		{
			$this->checkSkip('log file', 'no log file to count');
		}
		else
		{
			$fileLevel = MonologConfig::levelFor('file', 'monolog-validate', FileMinimumLogLevel::get());
			$expected = $this->atOrAbove($fileLevel);
			[$own, $others] = is_file($path) ? $this->sweepLines($path, $offset, $run) : [[], []];
			$written = count($own);
			$at = FileMinimumLogLevel::LEVELS[$fileLevel] ?? $fileLevel;

			$notes = [];
			if (MonologConfig::get('file', 'formatter') !== null)
			{
				$notes[] = 'custom formatter - every line mentioning this run was counted';
			}
			if ($others)
			{
				$notes[] = count($others) . ' other line' . (count($others) === 1 ? ' mentions' : 's mention')
					. ' this run - another record quoting it, such as a logged copy of the email - not counted';
			}
			$note = $notes ? ' (' . implode('; ', $notes) . ')' : '';

			if ($written === $expected)
			{
				$this->checkOk('log file', "{$written} of 8 written, as expected at {$at}{$note}");
			}
			else
			{
				$this->checkFail('log file', "{$written} of 8 written, but {$expected} were expected at {$at}{$note}");
				foreach (array_slice(array_merge($own, $others), 0, 12) AS $line)
				{
					$this->report->writeln('         ' . mb_substr(rtrim($line), 0, 160));
				}
			}
		}

		if (SendEmail::isEnabled())
		{
			$emailLevel = MonologConfig::levelFor('email', 'monolog-validate', EmailMinimumLogLevel::get());
			$count = $this->atOrAbove($emailLevel);
			$this->checkOk('email', "{$count} record(s) at " . (FileMinimumLogLevel::LEVELS[$emailLevel] ?? $emailLevel)
				. ' or above sent as one email to ' . SendEmail::getAddress() . ' - only its arrival proves delivery');
		}
		else
		{
			$this->checkSkip('email', 'email is off');
		}

		if (SlackWebhook::isEnabled())
		{
			$slackLevel = MonologConfig::levelFor('slack', 'monolog-validate', SlackMinimumLogLevel::get());
			$this->checkOk('slack', $this->atOrAbove($slackLevel) . ' record(s) at ' . (FileMinimumLogLevel::LEVELS[$slackLevel] ?? $slackLevel)
				. ' or above posted as one message - a failed post shows in the server error log below');
		}
		else
		{
			$this->checkSkip('slack', 'Slack is off');
		}

		/** @var array<int, array{message: string}> $errors the column is text, not null */
		$errors = $db->fetchAll('SELECT message FROM xf_error_log WHERE error_id > ? ORDER BY error_id', $errorsBefore);
		$errors
			? $this->checkFail('server error log', count($errors) . ' new: ' . strtok($errors[0]['message'], "\n"))
			: $this->checkOk('server error log', 'nothing logged during the sweep');
	}

	private function atOrAbove(int $level): int
	{
		return count(array_filter(array_keys(FileMinimumLogLevel::LEVELS), function ($l) use ($level)
		{
			return $l >= $level;
		}));
	}

	/**
	 * The lines from where the file ended before the sweep that carry this run's id, split into the
	 * sweep's own records and anything else mentioning it. A record elsewhere can quote the sweep -
	 * a mail transport logging the email it sent, say - and must not be counted as one of its eight.
	 *
	 * @return array{0: string[], 1: string[]} [own records, other lines mentioning the run]
	 */
	private function sweepLines(string $path, int $offset, string $run): array
	{
		clearstatcache(true, $path);
		$prefix = "monolog:validate {$run}: ";
		$custom = MonologConfig::get('file', 'formatter') !== null;

		$own = [];
		$others = [];
		$handle = fopen($path, 'r');
		if ($handle === false)
		{
			// unreadable as this user: nothing is counted, so the count fails rather than the sweep
			return [[], []];
		}

		fseek($handle, $offset);
		while (($line = fgets($handle)) !== false)
		{
			if (strpos($line, "monolog:validate {$run}") === false)
			{
				continue;
			}

			if ($custom || $this->isSweepRecord($line, $prefix))
			{
				$own[] = $line;
			}
			else
			{
				$others[] = $line;
			}
		}
		fclose($handle);

		return [$own, $others];
	}

	/**
	 * One of the sweep's own records, in either built-in format: on the monolog-validate channel,
	 * with a message that starts with the sweep's. A custom formatter's layout is unknown, so the
	 * caller counts mentions instead and says so.
	 */
	private function isSweepRecord(string $line, string $prefix): bool
	{
		$json = json_decode(trim($line), true);
		if (is_array($json))
		{
			return ($json['channel'] ?? '') === 'monolog-validate'
				&& is_string($json['message'] ?? null) && strpos($json['message'], $prefix) === 0;
		}

		return (bool) preg_match('/^\[[^\]]*\] monolog-validate\.[A-Z]+: ' . preg_quote($prefix, '/') . '/', $line);
	}
}
