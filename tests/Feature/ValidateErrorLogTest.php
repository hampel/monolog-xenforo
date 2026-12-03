<?php namespace Tests\Feature;

use Hampel\Monolog\Cli\Command\Validate;
use Hampel\Testing\Concerns\UsesDatabaseTransactions;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\TestCase;

/**
 * The sweep's last row reads xf_error_log for what was written while it ran, so these tests use the
 * forum's real error log rather than the fake every test starts with; the transaction removes the
 * rows they write.
 */
class ValidateErrorLogTest extends TestCase
{
	use UsesDatabaseTransactions;

	protected function setUp(): void
	{
		parent::setUp();

		$internalData = $this->useTemporaryInternalData();
		$this->fakesMail();
		$this->usesRealErrorLog();

		// XenForo writes the error log only once installed, and caches whether it is for the rest
		// of the process, so the lock goes in before anything asks - and a run where an earlier
		// test already got "not installed" fails here, rather than passing with nothing written.
		file_put_contents($internalData . '/install-lock.php', '<?php return true;');
		$this->assertTrue(\XF\Util\File::installLockExists(false), 'XenForo has cached that it is not installed, so it will not write the error log');
	}

	/**
	 * A failed post never reaches the code that logged; it goes to the server error log, and the
	 * sweep reports it as a failure - with the webhook, which Guzzle puts in its message, removed.
	 */
	public function test_a_failed_slack_post_is_a_failure_in_the_sweep(): void
	{
		$before = $this->lastErrorId();
		$this->fakesHttp([new \GuzzleHttp\Psr7\Response(404, [], 'no_service')]);
		$this->setOption('monologSlack', ['enabled' => true, 'webhook' => 'https://hooks.slack.com/services/T/B/secret']);

		[$code, $output] = $this->runValidate();

		$this->assertSame(1, $code);
		$this->assertMatchesRegularExpression('/\[fail\] server error log +1 new: Monolog: posting to Slack failed/', $output);
		$this->assertStringNotContainsString('secret', $output);

		$rows = \XF::db()->fetchAllColumn('SELECT message FROM xf_error_log WHERE error_id > ?', $before);
		$this->assertCount(1, $rows);
		$this->assertIsString($rows[0]);
		$this->assertStringNotContainsString('secret', $rows[0]);
	}

	public function test_a_clean_sweep_finds_nothing_new_in_the_server_error_log(): void
	{
		[$code, $output] = $this->runValidate();

		$this->assertSame(0, $code);
		$this->assertMatchesRegularExpression('/\[ ok \] server error log +nothing logged during the sweep/', $output);
	}

	private function lastErrorId(): int
	{
		$id = \XF::db()->fetchOne('SELECT MAX(error_id) FROM xf_error_log');

		return is_numeric($id) ? (int) $id : 0;
	}

	/**
	 * @return array{0: int, 1: string}
	 */
	private function runValidate(): array
	{
		$tester = new CommandTester(new Validate());
		$code = $tester->execute([], ['decorated' => false]);

		return [$code, $tester->getDisplay()];
	}
}
