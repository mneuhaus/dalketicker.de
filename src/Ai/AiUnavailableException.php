<?php

declare(strict_types=1);

namespace App\Ai;

/**
 * Thrown when the AI API is unreachable or answers unusably (transport
 * failure, timeout, HTTP >= 400, error payload, truncated or tool-less
 * response). Callers abort the current run WITHOUT marking the batch as
 * processed — already stored batches stay saved, the rest is retried on the
 * next run. Distinct from "API answered with tool calls but skipped an event",
 * which is recorded as skipped/done by the commands. One subtype behaves
 * differently: {@see AiDeclinedException}.
 */
class AiUnavailableException extends \RuntimeException
{
}
