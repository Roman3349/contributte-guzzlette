<?php declare(strict_types = 1);

namespace Tests\Cases;

use Contributte\Guzzlette\ClientFactory;
use Contributte\Guzzlette\DI\GuzzleExtension;
use Contributte\Tester\Environment;
use Contributte\Tester\Toolkit;
use GuzzleHttp\Client;
use Nette\DI\Compiler;
use Nette\DI\Container;
use Nette\DI\ContainerLoader;
use Nette\DI\InvalidConfigurationException;
use Tester\Assert;

require_once __DIR__ . '/../bootstrap.php';

Toolkit::test(function (): void {
	$loader = new ContainerLoader(Environment::getTestDir(), true);
	$class = $loader->load(function (Compiler $compiler): void {
		$compiler->addConfig([
			'guzzle' => [
				'debug' => true,
			],
		]);
		$compiler->addExtension('guzzle', new GuzzleExtension());
	}, [getmypid(), 1]);

	/** @var Container $container */
	$container = new $class();

	Assert::count(1, $container->findByType(Client::class));
	Assert::count(1, $container->findByType(ClientFactory::class));
});

Toolkit::test(function (): void {
	$loader = new ContainerLoader(Environment::getTestDir(), true);
	$class = $loader->load(function (Compiler $compiler): void {
		$compiler->addConfig([
			'guzzle' => [
				'debug' => false,
			],
		]);
		$compiler->addExtension('guzzle', new GuzzleExtension());
	}, [getmypid(), 2]);

	/** @var Container $container */
	$container = new $class();

	Assert::count(1, $container->findByType(Client::class));
	Assert::count(1, $container->findByType(ClientFactory::class));
});

Toolkit::test(function (): void {
	$loader = new ContainerLoader(Environment::getTestDir(), true);
	$class = $loader->load(function (Compiler $compiler): void {
		$compiler->setDynamicParameterNames(['guzzle-client']);
		$compiler->addConfig([
			'parameters' => [
				'guzzle-client' => [],
			],
			'guzzle' => [
				'client' => '%guzzle-client%',
			],
		]);
		$compiler->addExtension('guzzle', new GuzzleExtension());
	}, [getmypid(), 3]);

	/** @var Container $container */
	$container = new $class();

	Assert::count(1, $container->findByType(Client::class));
	Assert::count(1, $container->findByType(ClientFactory::class));
});

// Client config is merged with the default one and with other layers
Toolkit::test(function (): void {
	$configs = [
		[[[]], 30, null],
		[[['client' => ['connect_timeout' => 5]]], 30, 5],
		[[['client' => ['timeout' => 10]], ['client' => ['connect_timeout' => 5]]], 10, 5],
	];

	foreach ($configs as $key => [$layers, $timeout, $connectTimeout]) {
		$loader = new ContainerLoader(Environment::getTestDir(), true);
		$class = $loader->load(function (Compiler $compiler) use ($layers): void {
			$compiler->addExtension('guzzle', new GuzzleExtension());

			foreach ($layers as $layer) {
				$compiler->addConfig(['guzzle' => $layer]);
			}
		}, [getmypid(), 'client', $key]);

		/** @var Container $container */
		$container = new $class();
		$client = $container->getByType(Client::class);

		Assert::same($timeout, $client->getConfig('timeout'));
		Assert::same($connectTimeout, $client->getConfig('connect_timeout'));
	}

	Assert::exception(function (): void {
		(new ContainerLoader(Environment::getTestDir(), true))->load(function (Compiler $compiler): void {
			$compiler->addExtension('guzzle', new GuzzleExtension());
			$compiler->addConfig(['guzzle' => ['client' => 'timeout']]);
		}, [getmypid(), 'client', 'invalid']);
	}, InvalidConfigurationException::class, '~client.+ expects to be .*array~');
});

Toolkit::test(function (): void {
	$loader = new ContainerLoader(Environment::getTestDir(), true);
	$class = $loader->load(function (Compiler $compiler): void {
		$compiler->addConfig([
			'guzzle' => [
				'tracy' => true,
				'app' => 'AcmeTest/1.0',
				'logger' => [
					'formatter' => '[{method}] {uri} {code}',
				],
			],
		]);
		$compiler->addExtension('guzzle', new GuzzleExtension());
	}, [getmypid(), 4]);

	/** @var Container $container */
	$container = new $class();

	Assert::count(1, $container->findByType(Client::class));
	Assert::count(1, $container->findByType(ClientFactory::class));
});
