<?php

declare(strict_types=1);

namespace Hexgate\Channel;

/**
 * A failure the operator can act on. The message is written to be read by a
 * human in a toast: name the problem, then the recovery.
 */
class ChannelException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $hint = null,
        public readonly int $status = 400,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
