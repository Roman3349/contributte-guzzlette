<?php declare(strict_types = 1);

namespace Tests\Cases;

use ArrayObject;
use Contributte\Guzzlette\ClientFactory;
use Contributte\Guzzlette\SnapshotStack;
use Contributte\Tester\Toolkit;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LogLevel;
use Tester\Assert;
use Tests\Fixtures\MemoryLogger;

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

// Middlewares are not duplicated in a shared stack
Toolkit::test(function (): void {
	foreach ([true, false] as $defaults) {
		$logger = new MemoryLogger();
		$snapshotStack = new SnapshotStack();
		$factory = new ClientFactory($snapshotStack, true);
		$factory->setLogger($logger);
		$factory->setHandlerStack(HandlerStack::create(new MockHandler([new Response(200), new Response(200)])));

		if ($defaults) {
			$factory->withDefaults();
		}

		$first = $factory->createClient();
		$second = $factory->createClient();
		$first->request('GET', '/');
		$second->request('GET', '/');

		Assert::count(2, $snapshotStack->getSnapshots());
		Assert::count($defaults ? 2 : 0, $logger->records);
	}
});

// Middleware replaced after creation of the first client is not called
Toolkit::test(function (): void {
	$loggers = [new MemoryLogger(), new MemoryLogger()];
	$snapshotStack = new SnapshotStack();
	$factory = new ClientFactory($snapshotStack, true);
	$factory->setHandlerStack(HandlerStack::create(new MockHandler([new Response(200)])));

	$factory->withLog($loggers[0])->createClient();
	$factory->withTracy()->withLog($loggers[1])->createClient()->request('GET', '/');

	Assert::count(1, $snapshotStack->getSnapshots());
	Assert::count(0, $loggers[0]->records);
	Assert::count(1, $loggers[1]->records);
});

// Middleware registered under multiple names is kept
Toolkit::test(function (): void {
	$calls = new ArrayObject();
	$middleware = function (callable $handler) use ($calls): callable {
		$calls->append(true);

		return $handler;
	};

	(new ClientFactory(new SnapshotStack()))
		->with($middleware, 'first')
		->with($middleware, 'second')
		->createClient(['handler' => new MockHandler([new Response(200)])])
		->request('GET', '/');

	Assert::count(2, $calls);
});

// Middlewares are called in order of their registration, also in a stack used repeatedly
Toolkit::test(function (): void {
	$calls = new ArrayObject();
	$middleware = static fn (string $name): callable => Middleware::tap(function () use ($calls, $name): void {
		$calls->append($name);
	});

	$factory = (new ClientFactory(new SnapshotStack()))
		->with($middleware('auth'), 'auth')
		->with($middleware('cache'), 'cache');
	$stack = HandlerStack::create(new MockHandler([new Response(200), new Response(200), new Response(200)]));
	$stack->push($middleware('foreign'), 'foreign');

	foreach ([1, 2] as $ignored) {
		$calls->exchangeArray([]);
		$client = $factory->createClient(['handler' => $stack]);
		$client->request('GET', '/');

		// The first added middleware is the outermost one
		Assert::same(['foreign', 'auth', 'cache'], $calls->getArrayCopy());
	}

	// Middleware may be removed by its name
	$calls->exchangeArray([]);
	$stack->remove('auth');
	$client->request('GET', '/');
	Assert::same(['foreign', 'cache'], $calls->getArrayCopy());
});

// Handler which cannot be called is ignored
Toolkit::test(function (): void {
	$factory = new ClientFactory(new SnapshotStack());
	$factory->setHandlerStack(HandlerStack::create(new MockHandler([new Response(201)])));

	Assert::same(201, $factory->createClient(['handler' => 'unknown'])->request('GET', '/')->getStatusCode());
});

// Foreign middlewares of a shared stack are kept, stack may be shared by more factories
Toolkit::test(function (): void {
	$calls = new ArrayObject();
	$stack = HandlerStack::create(new MockHandler([new Response(200), new Response(200)]));
	$stack->push(Middleware::tap(function (RequestInterface $request) use ($calls): void {
		$calls->append((string) $request->getUri());
	}), 'foreign');
	$snapshotStacks = [new SnapshotStack(), new SnapshotStack()];

	foreach ($snapshotStacks as $snapshotStack) {
		$client = (new ClientFactory($snapshotStack, true))->createClient(['handler' => $stack]);
	}

	$client->request('GET', '/foo');
	$client->request('GET', '/bar');

	Assert::same(['/foo', '/bar'], $calls->getArrayCopy());
	Assert::count(2, $snapshotStacks[0]->getSnapshots());
	Assert::count(2, $snapshotStacks[1]->getSnapshots());
});

// Requests are not collected without debug
Toolkit::test(function (): void {
	$snapshotStack = new SnapshotStack();
	$factory = (new ClientFactory($snapshotStack))->withTracy();

	$factory->createClient(['handler' => new MockHandler([new Response(200)])])->request('GET', '/');

	Assert::count(0, $snapshotStack->getSnapshots());
});

// Level of default log middleware does not change the explicit one
Toolkit::test(function (): void {
	$levels = [
		[static fn (ClientFactory $factory): ClientFactory => $factory->withDefaults(), LogLevel::WARNING],
		[static fn (ClientFactory $factory): ClientFactory => $factory->withLog(), LogLevel::DEBUG],
		[static fn (ClientFactory $factory): ClientFactory => $factory->withLog(level: LogLevel::NOTICE), LogLevel::NOTICE],
		[static fn (ClientFactory $factory): ClientFactory => $factory->withDefaults()->withLog(level: LogLevel::NOTICE), LogLevel::NOTICE],
	];

	foreach ($levels as [$configure, $level]) {
		$logger = new MemoryLogger();
		$factory = new ClientFactory(new SnapshotStack());
		$factory->setLogger($logger);
		$factory->setLogLevel(LogLevel::WARNING);

		$configure($factory)->createClient(['handler' => new MockHandler([new Response(200)])])->request('GET', '/');

		Assert::same([$level], array_column($logger->records, 0));
	}

	// Default level and missing logger
	$logger = new MemoryLogger();
	$factory = new ClientFactory(new SnapshotStack());
	$factory->withDefaults()->createClient(['handler' => new MockHandler([new Response(200)])])->request('GET', '/');
	$factory->setLogger($logger);
	$factory->withDefaults()->createClient(['handler' => new MockHandler([new Response(200)])])->request('GET', '/');

	Assert::same([LogLevel::DEBUG], array_column($logger->records, 0));
});

// Headers of factory are merged with headers of client
Toolkit::test(function (): void {
	$factory = (new ClientFactory(new SnapshotStack()))->withUserAgent('Guzzlette/1.0');

	$headers = $factory->createClient(['headers' => ['X-Foo' => 'bar']])->getConfig('headers');
	Assert::same(['User-Agent' => 'Guzzlette/1.0', 'X-Foo' => 'bar'], $headers);

	$headers = $factory->createClient(['headers' => ['user-agent' => 'Client/1.0']])->getConfig('headers');
	Assert::same(['user-agent' => 'Client/1.0'], $headers);

	// Without headers of client and without headers of factory
	Assert::same(['User-Agent' => 'Guzzlette/1.0'], $factory->createClient()->getConfig('headers'));
	Assert::same('bar', (new ClientFactory(new SnapshotStack()))->createClient(['headers' => ['X-Foo' => 'bar']])->getConfig('headers')['X-Foo']);
});

// Headers are sent once regardless of case of their names
Toolkit::test(function (): void {
	$handler = new MockHandler([new Response(200), new Response(200)]);
	$factory = (new ClientFactory(new SnapshotStack()))->withHeaders(['accept' => 'text/html', 'X-Token' => 'factory', 'X-App' => 'foo']);
	$client = $factory->createClient(['handler' => $handler, 'headers' => ['Accept' => 'application/json', 'x-token' => 'client']]);

	$client->request('GET', 'http://example.com/');
	$request = $handler->getLastRequest();
	Assert::same(['application/json'], $request->getHeader('Accept'));
	Assert::same(['client'], $request->getHeader('X-Token'));
	Assert::same(['foo'], $request->getHeader('X-App'));

	// Factory is not changed by headers of client
	$factory->createClient(['handler' => $handler])->request('GET', 'http://example.com/');
	Assert::same(['factory'], $handler->getLastRequest()->getHeader('X-Token'));
});
