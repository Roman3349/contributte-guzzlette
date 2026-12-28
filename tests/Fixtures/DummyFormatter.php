<?php declare(strict_types = 1);

namespace Tests\Fixtures;

use GuzzleHttp\MessageFormatterInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

final class DummyFormatter implements MessageFormatterInterface
{

	public function format(RequestInterface $request, ?ResponseInterface $response = null, ?Throwable $error = null): string
	{
		return 'dummy';
	}

}
