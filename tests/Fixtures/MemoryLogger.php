<?php declare(strict_types = 1);

namespace Tests\Fixtures;

use Psr\Log\AbstractLogger;
use Stringable;

final class MemoryLogger extends AbstractLogger
{

	/** @var array<array{mixed, string}> */
	public array $records = [];

	/**
	 * @param mixed[] $context
	 */
	public function log(mixed $level, string|Stringable $message, array $context = []): void
	{
		$this->records[] = [$level, (string) $message];
	}

}
