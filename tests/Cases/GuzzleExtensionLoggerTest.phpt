<?php declare(strict_types = 1);

namespace Tests\Cases;

use Contributte\Guzzlette\ClientFactory;
use Contributte\Guzzlette\DI\GuzzleExtension;
use Contributte\Tester\Toolkit;
use Contributte\Tester\Utils\ContainerBuilder;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\MessageFormatter;
use GuzzleHttp\Psr7\Response;
use Nette\DI\Compiler;
use Nette\DI\Definitions\Statement;
use Nette\DI\InvalidConfigurationException;
use Tester\Assert;
use Tests\Fixtures\DummyFormatter;
use Tests\Fixtures\LoggingFactory;
use Tests\Fixtures\MemoryLogger;

require_once __DIR__ . '/../bootstrap.php';

/**
 * @param mixed[] $config
 * @return array<array{mixed, string}>
 */
function logRequest(array $config, ?string $preset = 'default'): array
{
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler) use ($config, $preset): void {
			$compiler->addExtension('guzzle', new GuzzleExtension());
			$compiler->addConfig([
				'guzzle' => ['preset' => $preset, 'logger' => $config],
				'services' => [
					'logger' => MemoryLogger::class,
					'factory' => LoggingFactory::class,
					'formatter' => DummyFormatter::class,
				],
			]);
		})->build();

	$container->getByType(ClientFactory::class)
		->createClient(['handler' => HandlerStack::create(new MockHandler([new Response(200)]))])
		->request('GET', 'http://example.com/');

	return $container->getByType(MemoryLogger::class)->records;
}

// Existing service and result of its method are used as logger
Toolkit::test(function (): void {
	Assert::count(1, logRequest(['logger' => '@logger']));
	Assert::count(1, logRequest(['logger' => '@factory::getLogger']));
	Assert::count(1, logRequest(['logger' => '@' . MemoryLogger::class]));
	Assert::count(1, logRequest(['logger' => new Statement('@factory::getLogger')]));
});

// Class name and statement create a new logger, registered one is not used
Toolkit::test(function (): void {
	Assert::same([], logRequest(['logger' => MemoryLogger::class]));
	Assert::same([], logRequest(['logger' => new Statement(MemoryLogger::class)]));
});

// Registered logger is used by default, nothing is logged without preset
Toolkit::test(function (): void {
	Assert::count(1, logRequest([]));
	Assert::same([], logRequest([], null));
	Assert::same([], logRequest(['logger' => '@logger'], null));
});

// Level
Toolkit::test(function (): void {
	Assert::same('debug', logRequest([])[0][0]);
	Assert::same('info', logRequest(['level' => 'info'])[0][0]);
	Assert::same('error', logRequest(['level' => 'ERROR'])[0][0]);

	foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'] as $level) {
		foreach ([$level, strtoupper($level), ucfirst($level)] as $configured) {
			Assert::same([$level], array_column(logRequest(['level' => $configured]), 0));
		}
	}

	foreach (['unknown', '', 200, null] as $level) {
		Assert::exception(
			fn () => logRequest(['level' => $level]),
			InvalidConfigurationException::class,
			"~level' expects to be 'debug'\|'info'\|'notice'\|'warning'\|'error'\|'critical'\|'alert'\|'emergency', .+ given~"
		);
	}
});

// Formatter
Toolkit::test(function (): void {
	Assert::same('GET 200', logRequest(['formatter' => '{method} {code}'])[0][1]);
	Assert::same('dummy', logRequest(['formatter' => DummyFormatter::class])[0][1]);
	Assert::same('dummy', logRequest(['formatter' => new Statement(DummyFormatter::class)])[0][1]);
	Assert::same('dummy', logRequest(['formatter' => '@formatter'])[0][1]);
	Assert::same('dummy', logRequest(['formatter' => '@factory::getFormatter'])[0][1]);
	Assert::same('dummy', logRequest(['formatter' => '@' . DummyFormatter::class])[0][1]);
	Assert::same('dummy', logRequest(['formatter' => new Statement('@factory::getFormatter')])[0][1]);
	Assert::same('GET 200', logRequest(['formatter' => new Statement(MessageFormatter::class, ['{method} {code}'])])[0][1]);
	Assert::contains('"GET / HTTP/1.1" 200', logRequest([])[0][1]);

	// Template with characters of reference to method
	Assert::same('GET::200 @example.com', logRequest(['formatter' => '{method}::{code} @{host}'])[0][1]);
});
