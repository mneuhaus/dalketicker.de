<?php

declare(strict_types=1);

namespace App\Ai;

/**
 * The API is up but declined this particular request (stop reason "refusal").
 * Unlike an outage this says nothing about the next batch — and retrying the
 * same input gives the same answer. Callers therefore skip the batch and carry
 * on; aborting would park the nightly run in front of the same batch forever.
 */
final class AiDeclinedException extends AiUnavailableException
{
}
