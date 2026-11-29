<?php namespace Tests\Feature;

use Tests\TestCase;

/**
 * $config['monolog'] in config.php - the server owner's settings, which win over the options.
 */
class ConfigTest extends TestCase
{
	/** @var string */
	private $internalData;

	protected function setUp(): void
	{
		parent::setUp();

		$this->internalData = $this->useTemporaryInternalData();
		$this->setOption('monologAddVisitorExtra', false);
	}

	public function test_without_a_config_block_the_option_decides(): void
	{
		$this->monolog()->channel('myaddon')->error('from the option');

		$this->assertCount(1, $this->logLines('monolog.log'));
	}

	public function test_a_configured_absolute_file_is_used_as_given(): void
	{
		$this->setConfig('monolog', ['file' => ['path' => $this->internalData . '/absolute/app.log']]);

		$this->monolog()->channel('myaddon')->error('to an absolute path');

		$this->assertSame([], $this->logLines('monolog.log'));
		$this->assertCount(1, $this->logLines('absolute/app.log'));
	}

	public function test_a_configured_relative_file_is_inside_internal_data(): void
	{
		$this->setConfig('monolog', ['file' => ['path' => 'logs/app.log']]);

		$this->monolog()->channel('myaddon')->error('relative');

		$this->assertCount(1, $this->logLines('logs/app.log'));
	}

	public function test_the_configured_file_wins_over_a_disabled_option(): void
	{
		$this->setOption('monologLogFile', ['enabled' => false, 'logfile' => 'monolog.log']);
		$this->setConfig('monolog', ['file' => ['path' => 'app.log']]);

		$this->monolog()->channel('myaddon')->error('config wins');

		$this->assertCount(1, $this->logLines('app.log'));
	}

	public function test_a_configured_false_turns_the_file_off(): void
	{
		$this->setConfig('monolog', ['file' => false]);

		$this->monolog()->channel('myaddon')->error('nowhere');

		$this->assertSame([], $this->logLines('monolog.log'));
	}

	public function test_json_format_writes_one_monolog_record_per_line(): void
	{
		$this->setConfig('monolog', ['file' => ['format' => 'json']]);
		$this->setOption('monologAddVisitorExtra', true);

		$channel = $this->monolog()->channel('myaddon');
		$channel->warning('first', ['count' => 3]);
		$channel->error('second');

		$lines = $this->logLines();
		$this->assertCount(2, $lines);

		$record = $this->jsonLine($lines[0]);
		$this->assertSame('first', $record['message']);
		$this->assertSame(['count' => 3], $record['context']);
		$this->assertSame('WARNING', $record['level_name']);
		$this->assertSame(300, $record['level']);
		$this->assertSame('myaddon', $record['channel']);
		$this->assertArrayHasKey('datetime', $record);
		$this->assertIsArray($record['extra']);
		$this->assertArrayHasKey('visitor', $record['extra']);
	}

	public function test_an_exception_in_json_carries_its_stack_trace(): void
	{
		$this->setConfig('monolog', ['file' => ['format' => 'json']]);

		$this->monolog()->channel('myaddon')->error('failed', ['exception' => new \RuntimeException('boom')]);

		$record = $this->jsonLine($this->logLines()[0]);
		$this->assertIsArray($record['context']);
		$this->assertIsArray($record['context']['exception']);
		$this->assertArrayHasKey('trace', $record['context']['exception']);
	}

	public function test_an_unknown_format_falls_back_to_line(): void
	{
		$this->setConfig('monolog', ['file' => ['format' => 'yaml']]);

		$this->monolog()->channel('myaddon')->error('still written');

		$this->assertStringContainsString('] myaddon.ERROR: still written', $this->logLines()[0]);
	}
}
