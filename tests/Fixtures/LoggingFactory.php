<?php declare(strict_types = 1);

namespace Tests\Fixtures;

final class LoggingFactory
{

	public function __construct(
		private readonly MemoryLogger $logger,
	)
	{
	}

	public function getLogger(): MemoryLogger
	{
		return $this->logger;
	}

	public function getFormatter(): DummyFormatter
	{
		return new DummyFormatter();
	}

}
