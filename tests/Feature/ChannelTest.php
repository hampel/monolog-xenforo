<?php namespace Tests\Feature;

use Psr\Log\LoggerInterface;
use Tests\TestCase;

/**
 * channel(), the 5.0 consumer API.
 */
class ChannelTest extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();

		$this->useTemporaryInternalData();
		$this->setOption('monologAddVisitorExtra', false);
	}

	public function test_a_channel_is_a_psr3_logger(): void
	{
		$this->assertInstanceOf(LoggerInterface::class, $this->app()['monolog']->channel('myaddon'));
	}

	public function test_asking_for_a_channel_twice_returns_the_same_logger(): void
	{
		$monolog = $this->app()['monolog'];

		$this->assertSame($monolog->channel('myaddon'), $monolog->channel('myaddon'));
	}

	public function test_a_channel_writes_under_its_own_name(): void
	{
		$this->app()['monolog']->channel('myaddon')->warning('something happened');

		$this->assertStringContainsString('] myaddon.WARNING: something happened', $this->logLines()[0]);
	}

	/**
	 * Monolog 3 throws building a handler at a number that is not a level, so a stored one would
	 * stop every channel writing; Monolog 2 accepted it. Run under MONOLOG3=1 to see the first.
	 */
	public function test_a_stored_level_that_is_not_a_level_still_writes_at_the_default(): void
	{
		$this->setOption('monologFileMinimumLogLevel', 123);

		$logger = $this->app()['monolog']->channel('myaddon');
		$logger->notice('below warning');
		$logger->warning('at warning');

		$lines = $this->logLines();
		$this->assertCount(1, $lines);
		$this->assertStringContainsString('myaddon.WARNING: at warning', $lines[0]);
	}

	/**
	 * 4.x pushed the default handlers onto a shared logger, so whether a logger carried them
	 * depended on what had been resolved earlier in the request.
	 */
	public function test_a_record_is_written_once_whatever_was_resolved_before_it(): void
	{
		$monolog = $this->app()['monolog'];

		$monolog->channel('first')->warning('one');
		$monolog->channel('second')->warning('two');
		$monolog->newChannel('third')->warning('three');

		$this->assertCount(3, $this->logLines());
	}

	public function test_new_channel_is_an_alias_for_channel(): void
	{
		$monolog = $this->app()['monolog'];

		$this->assertSame($monolog->channel('myaddon'), $monolog->newChannel('myaddon'));
	}
}
