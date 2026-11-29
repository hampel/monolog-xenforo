<?php namespace Tests\Unit;

use Hampel\Monolog\Check\HealthCheck;
use Hampel\Monolog\Listener;
use Tests\TestCase;

/**
 * The declaration to Hampel/AdminApi of which monolog:validate checks it may run over HTTP. It goes
 * stale silently: a check added to HealthCheck and not declared runs at a shell and never over the
 * API, and a declared method that has gone fails every call. Nothing here needs the Admin API
 * installed, so the contract it enforces is asserted here rather than borrowed from it.
 */
class ValidateDeclarationTest extends TestCase
{
	/** The only check the API must not run: it calls config.php's factories, which are any code. */
	private const NOT_API_SAFE = ['stack'];

	public function test_it_declares_checks_for_this_add_on_only(): void
	{
		$validators = $this->validators();

		$this->assertSame(['Hampel/Monolog'], array_keys($validators));
		$this->assertSame(HealthCheck::class, $validators['Hampel/Monolog']['class']);
	}

	public function test_every_check_is_declared_and_every_declaration_is_a_check(): void
	{
		$this->assertEqualsCanonicalizing($this->checkMethods(),
			array_column($this->declared(), 'method'));
	}

	/**
	 * The command is the other caller, and a check it does not render is one the API reports and
	 * nobody at a shell sees. Read from the source because the calls are callables, not names.
	 */
	public function test_the_validate_command_renders_every_check(): void
	{
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/Cli/Command/Validate.php');

		foreach ($this->checkMethods() AS $method)
		{
			$this->assertStringContainsString("[\$checks, '{$method}']", $source,
				"monolog:validate does not render {$method}()");
		}
	}

	/**
	 * The Admin API refuses an id or label outside these, and they are the only text it returns.
	 * It counts a label's length in bytes, so strlen, not mb_strlen.
	 */
	public function test_every_declared_check_meets_the_admin_api_contract(): void
	{
		foreach ($this->declared() AS $id => $check)
		{
			$this->assertMatchesRegularExpression('/^[a-z0-9_]{1,50}$/', (string) $id);
			$this->assertNotSame('', $check['label'], $id);
			$this->assertLessThanOrEqual(100, strlen($check['label']), "label of {$id}, in bytes");
		}
	}

	/**
	 * Which checks the API may run is a decision, so it is pinned: every check that only reads is
	 * marked safe, and the one that runs config.php's code is not.
	 */
	public function test_only_the_checks_that_only_read_are_marked_safe_for_the_api(): void
	{
		$unsafe = array_keys(array_filter($this->declared(), function (array $check)
		{
			return !($check['api'] ?? false);
		}));

		$this->assertSame(self::NOT_API_SAFE, $unsafe);
	}

	/**
	 * What the Admin API reads from a row is its outcome, so anything but a list of three strings
	 * with a known outcome would count wrongly there and render wrongly at the shell.
	 */
	public function test_every_check_returns_rows_of_outcome_label_and_detail(): void
	{
		$checks = new HealthCheck(\XF::app());
		$outcomes = [HealthCheck::OK, HealthCheck::WARN, HealthCheck::FAIL, HealthCheck::SKIP];

		foreach ($this->checkMethods() AS $method)
		{
			$rows = $checks->$method();

			$this->assertIsArray($rows, $method);
			$this->assertNotEmpty($rows, "{$method}() returned no rows");
			$this->assertTrue(array_is_list($rows), "{$method}() did not return a list");

			foreach ($rows AS $row)
			{
				$this->assertIsArray($row, $method);
				$this->assertTrue(array_is_list($row) && count($row) === 3, "{$method}() returned a malformed row");
				$this->assertContains($row[0], $outcomes, $method);
				$this->assertIsString($row[1], $method);
				$this->assertIsString($row[2], $method);
			}
		}
	}

	/**
	 * The detail never leaves the forum over the API, but the command prints it, so the webhook
	 * - the one credential - must be in no row even with Slack on.
	 */
	public function test_no_check_puts_the_slack_webhook_in_a_row(): void
	{
		$webhook = 'https://hooks.slack.example/services/T000/B000/not-a-real-secret';
		$this->setOption('monologSlack', ['enabled' => true, 'webhook' => $webhook]);

		$checks = new HealthCheck(\XF::app());
		$this->assertSame(HealthCheck::OK, $checks->slackLevel()[0][0], 'Slack is not on, so this proves nothing');

		foreach ($this->checkMethods() AS $method)
		{
			// the rows' own text: json_encode would escape the slashes, and the URL could never match
			$rows = $checks->$method();
			$this->assertIsArray($rows);
			$text = '';
			foreach ($rows AS $row)
			{
				$this->assertIsArray($row);
				foreach ($row AS $cell)
				{
					$this->assertIsString($cell);
					$text .= $cell . "\n";
				}
			}
			$this->assertStringNotContainsString($webhook, $text, $method);
		}
	}

	/**
	 * @return array<string, array{class: class-string, checks: array<string, array{label: string, method: string, api?: bool}>}>
	 */
	private function validators(): array
	{
		$validators = [];
		Listener::adminApiValidate($validators);

		return $validators;
	}

	/**
	 * @return array<string, array{label: string, method: string, api?: bool}>
	 */
	private function declared(): array
	{
		return $this->validators()['Hampel/Monolog']['checks'];
	}

	/**
	 * @return string[] HealthCheck's own public methods, less the constructor and its get* helpers
	 */
	private function checkMethods(): array
	{
		$methods = array_filter(
			(new \ReflectionClass(HealthCheck::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
			fn (\ReflectionMethod $m) => $m->class === HealthCheck::class && !$m->isConstructor()
				&& strpos($m->name, 'get') !== 0
		);

		$names = array_column($methods, 'name');
		$this->assertNotEmpty($names, 'no checks found on HealthCheck');

		return $names;
	}
}
