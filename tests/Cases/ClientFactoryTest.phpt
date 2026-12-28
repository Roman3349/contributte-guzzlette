<?php declare(strict_types = 1);

namespace Tests\Cases;

use ArrayObject;
use Contributte\Guzzlette\ClientFactory;
use Contributte\Guzzlette\SnapshotStack;
use Contributte\Tester\Toolkit;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Tester\Assert;

require_once __DIR__ . '/../bootstrap.php';

// Handler which is not a stack is used
Toolkit::test(function (): void {
	$snapshotStack = new SnapshotStack();
	$factory = new ClientFactory($snapshotStack, true);

	$client = $factory->createClient(['handler' => new MockHandler([new Response(202)])]);

	Assert::same(202, $client->request('GET', 'http://127.0.0.1:1/')->getStatusCode());
	Assert::count(1, $snapshotStack->getSnapshots());
});

// Each kind of callable is used as handler, handler stack is used itself
Toolkit::test(function (): void {
	$response = new Response(202);
	$handlers = [
		'closure' => static fn (): PromiseInterface => Create::promiseFor($response),
		'object' => new MockHandler([$response]),
		'stack' => HandlerStack::create(new MockHandler([$response])),
	];

	foreach ($handlers as $kind => $handler) {
		$client = (new ClientFactory(new SnapshotStack()))->createClient(['handler' => $handler, 'timeout' => 5]);

		Assert::same($response, $client->request('GET', 'http://127.0.0.1:1/'), $kind);
		Assert::same(5, $client->getConfig('timeout'), $kind);
		Assert::type(HandlerStack::class, $client->getConfig('handler'), $kind);
		Assert::same($kind === 'stack', $client->getConfig('handler') === $handler, $kind);
	}
});

// Error response is processed by default middlewares of the created stack
Toolkit::test(function (): void {
	$client = (new ClientFactory(new SnapshotStack()))->createClient(['handler' => new MockHandler([new Response(404), new Response(404)])]);

	Assert::exception(fn () => $client->request('GET', 'http://127.0.0.1:1/'), ClientException::class);
	Assert::same(404, $client->request('GET', 'http://127.0.0.1:1/', ['http_errors' => false])->getStatusCode());
});

// Handler of client takes precedence over stack of factory, which is used without it
Toolkit::test(function (): void {
	$factory = new ClientFactory(new SnapshotStack());
	$factory->setHandlerStack(HandlerStack::create(new MockHandler([new Response(201)])));

	Assert::same(202, $factory->createClient(['handler' => new MockHandler([new Response(202)])])->request('GET', '/')->getStatusCode());
	Assert::same(201, $factory->createClient()->request('GET', '/')->getStatusCode());
	Assert::type(HandlerStack::class, (new ClientFactory(new SnapshotStack()))->createClient(['handler' => null])->getConfig('handler'));
});
